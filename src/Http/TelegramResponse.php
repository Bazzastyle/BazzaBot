<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Http;

use Bazzastyle\BazzaBot\Exception\{HydrationException, TelegramApiException};

/**
 * Typed value object mirroring Telegram's response envelope
 * {ok, result, error_code, description, parameters}.
 */
final class TelegramResponse
{
    /**
     * @param bool $ok Whether Telegram reported success.
     * @param mixed $result The "result" payload (decoded JSON), on success.
     * @param int|null $errorCode Telegram error code, on failure.
     * @param string|null $description Human-readable error description, on failure.
     * @param array<string, mixed>|null $parameters Extra data such as retry_after or migrate_to_chat_id.
     */
    public function __construct(
        public readonly bool $ok,
        public readonly mixed $result = null,
        public readonly ?int $errorCode = null,
        public readonly ?string $description = null,
        public readonly ?array $parameters = null,
    ) {
    }

    /**
     * Builds a response from a raw Telegram JSON body.
     *
     * Malformed JSON yields a failed response instead of an exception.
     *
     * @param string $json Raw response body from Telegram.
     * @return self The decoded response; a failed one if the JSON is malformed.
     */
    public static function fromJson(string $json): self
    {
        $decoded = json_decode($json, false);

        if (!$decoded instanceof \stdClass) {
            return new self(false, null, null, 'Malformed JSON response from Telegram');
        }

        $parameters = null;
        if (isset($decoded->parameters) && $decoded->parameters instanceof \stdClass) {
            $parameters = (array) $decoded->parameters;
        }

        return new self(
            (bool) ($decoded->ok ?? false),
            $decoded->result ?? null,
            isset($decoded->error_code) ? (int) $decoded->error_code : null,
            $decoded->description ?? null,
            $parameters,
        );
    }

    /**
     * Returns the seconds Telegram asked to wait before retrying, if present.
     *
     * @return int|null Seconds to wait, or null when absent.
     */
    public function getRetryAfter(): ?int
    {
        $value = $this->parameters['retry_after'] ?? null;

        return $value === null ? null : (int) $value;
    }

    /**
     * Tells whether Telegram answered with HTTP 429 (too many requests).
     *
     * @return bool True for error code 429.
     */
    public function isRateLimited(): bool
    {
        return $this->errorCode === 429;
    }

    /**
     * Tells whether Telegram answered with a server-side error (5xx).
     *
     * Such errors say nothing about the request itself and are worth retrying.
     *
     * @return bool True for error codes 500-599.
     */
    public function isServerError(): bool
    {
        return $this->errorCode !== null && $this->errorCode >= 500 && $this->errorCode <= 599;
    }

    /**
     * Returns the id of the supergroup a group was upgraded to, if Telegram reported it.
     *
     * Telegram answers 400 "group chat was upgraded to a supergroup chat" with
     * parameters.migrate_to_chat_id: the old id is dead and must be replaced everywhere.
     *
     * @return int|null The new chat id, or null when the response is not a migration notice.
     */
    public function getMigrateToChatId(): ?int
    {
        $value = $this->parameters['migrate_to_chat_id'] ?? null;

        return is_int($value) || (is_string($value) && is_numeric($value)) ? (int) $value : null;
    }

    /**
     * Tells whether the user blocked the bot ("Forbidden: bot was blocked by the user").
     *
     * @return bool True when the recipient blocked the bot.
     */
    public function isBotBlocked(): bool
    {
        return $this->errorCode === 403 && $this->descriptionContains('bot was blocked by the user');
    }

    /**
     * Tells whether the target chat can no longer be written to, for a reason that will not go away.
     *
     * Covers a deactivated user, a bot kicked from (or not a member of) a group, and a chat that does not exist.
     *
     * @return bool True for permanent "chat gone" errors.
     */
    public function isChatUnavailable(): bool
    {
        if ($this->errorCode === 403) {
            return $this->descriptionContains('user is deactivated')
                || $this->descriptionContains('bot was kicked')
                || $this->descriptionContains('bot is not a member')
                || $this->descriptionContains('the group chat was deleted');
        }

        return $this->errorCode === 400 && $this->descriptionContains('chat not found');
    }

    /**
     * Tells whether the recipient is permanently unreachable (blocked bot or unavailable chat).
     *
     * Typical use: stop broadcasting to that chat and mark it inactive in the database.
     *
     * @return bool True when retrying later will not help.
     */
    public function isRecipientUnreachable(): bool
    {
        return $this->isBotBlocked() || $this->isChatUnavailable();
    }

    /**
     * Case-insensitive search in the error description.
     *
     * @param string $needle Lower-case fragment to look for.
     * @return bool True when the description contains it.
     */
    private function descriptionContains(string $needle): bool
    {
        return $this->description !== null && stripos($this->description, $needle) !== false;
    }

    /**
     * Returns the result as a typed object, e.g. resultAs(Message::class) after sendMessage().
     *
     * @template T of object
     * @param class-string<T> $class Concrete Types class the result is turned into.
     * @return T The hydrated result.
     * @throws HydrationException If the response is not ok, or the result is not an object matching $class.
     */
    public function resultAs(string $class): object
    {
        $this->assertHydratable();

        if (!$this->result instanceof \stdClass) {
            throw new HydrationException(sprintf('The result is %s, not an object', get_debug_type($this->result)));
        }

        return ObjectHydrator::hydrate($class, $this->result);
    }

    /**
     * Returns the result as a list of typed objects, e.g. resultListAs(ChatMember::class)-like lists.
     *
     * @template T of object
     * @param class-string<T> $class Concrete Types class of each element.
     * @return array<int, T> The hydrated elements, in order.
     * @throws HydrationException If the response is not ok, or the result is not a list of objects matching $class.
     */
    public function resultListAs(string $class): array
    {
        $this->assertHydratable();

        if (!is_array($this->result)) {
            throw new HydrationException(sprintf('The result is %s, not a list', get_debug_type($this->result)));
        }

        return ObjectHydrator::hydrateList($class, $this->result);
    }

    /**
     * Refuses to hydrate a failed response.
     *
     * @throws HydrationException If the response is not ok.
     */
    private function assertHydratable(): void
    {
        if (!$this->ok) {
            throw new HydrationException(sprintf(
                'Cannot read the result of a failed response: [%d] %s',
                $this->errorCode ?? 0,
                $this->description ?? 'unknown error',
            ));
        }
    }

    /**
     * Returns $this when ok, otherwise throws TelegramApiException.
     *
     * @param string $method Bot API method that was called, for the exception message.
     * @param array<string, mixed> $params the params sent for this call, for exception context
     * @return static This response, when ok.
     * @throws TelegramApiException If the response is not ok.
     */
    public function throwIfError(string $method = '', array $params = []): static
    {
        if (!$this->ok) {
            throw new TelegramApiException($this, $method, $params);
        }

        return $this;
    }
}
