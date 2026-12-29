<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Http;

use Bazzastyle\BazzaBot\Exception\TelegramApiException;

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
