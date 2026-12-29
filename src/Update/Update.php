<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Update;

use Bazzastyle\BazzaBot\Exception\{HydrationException, InvalidUpdateException};
use Bazzastyle\BazzaBot\Http\ObjectHydrator;
use Bazzastyle\BazzaBot\Types\{Chat, Message, User};

/**
 * Lightweight, typed wrapper around a raw Telegram Update. Covers the
 * common accessors (chat/from id, text, callback data, command parsing);
 * anything less common (photos, documents, location, ...) stays reachable
 * via the always-available raw stdClass.
 */
final class Update
{
    /** @var array<string, object|null> Typed objects already built, so repeated calls are free. */
    private array $typed = [];

    /**
     * Private: use fromJson() or fromStdClass().
     *
     * @param int $updateId Telegram update_id.
     * @param UpdateType $type Detected update type.
     * @param \stdClass $raw Decoded update, for fields without a dedicated accessor.
     */
    private function __construct(
        public readonly int $updateId,
        public readonly UpdateType $type,
        public readonly \stdClass $raw,
    ) {
    }

    /**
     * Builds an Update from a JSON string.
     *
     * @param string $json Raw update body.
     * @return self The parsed update.
     * @throws InvalidUpdateException If the JSON is not an object or lacks update_id.
     */
    public static function fromJson(string $json): self
    {
        $decoded = json_decode($json, false);

        if (!$decoded instanceof \stdClass) {
            throw new InvalidUpdateException('Update payload is not a valid JSON object');
        }

        return self::fromStdClass($decoded);
    }

    /**
     * Builds an Update from an already decoded object.
     *
     * @param \stdClass $update Decoded update object.
     * @return self The parsed update.
     * @throws InvalidUpdateException If update_id is missing.
     */
    public static function fromStdClass(\stdClass $update): self
    {
        if (!isset($update->update_id)) {
            throw new InvalidUpdateException('Update payload is missing "update_id"');
        }

        return new self((int) $update->update_id, UpdateType::detect($update), $update);
    }

    /**
     * Returns the chat id of the message, or of the message attached to a callback query; null if none.
     *
     * @return int|string|null The chat id, or null.
     */
    public function getChatId(): int|string|null
    {
        return self::prop(self::prop($this->message(), 'chat'), 'id')
            ?? self::prop(self::prop(self::prop($this->callbackQuery(), 'message'), 'chat'), 'id');
    }

    /**
     * Returns the id of the user who triggered the update; null for updates without one.
     *
     * @return int|null The user id, or null.
     */
    public function getFromId(): ?int
    {
        $id = self::prop($this->fromUser(), 'id');

        return $id !== null ? (int) $id : null;
    }

    /**
     * Returns the username of the user who triggered the update, if any.
     *
     * @return string|null The username, or null.
     */
    public function getFromUsername(): ?string
    {
        return self::prop($this->fromUser(), 'username');
    }

    /**
     * Returns the message text, or its caption when there is no text.
     *
     * @return string|null The text or caption, or null.
     */
    public function getText(): ?string
    {
        $message = $this->message();

        return self::prop($message, 'text') ?? self::prop($message, 'caption');
    }

    /**
     * Returns the id of the message, or of the message attached to a callback query.
     *
     * @return int|null The message id, or null.
     */
    public function getMessageId(): ?int
    {
        $id = self::prop($this->message(), 'message_id')
            ?? self::prop(self::prop($this->callbackQuery(), 'message'), 'message_id');

        return $id !== null ? (int) $id : null;
    }

    /**
     * Returns the callback_data of a callback query, if any.
     *
     * @return string|null The callback data, or null.
     */
    public function getCallbackData(): ?string
    {
        return self::prop($this->callbackQuery(), 'data');
    }

    /**
     * Returns the callback query id (needed by answerCallbackQuery), if any.
     *
     * @return string|null The callback query id, or null.
     */
    public function getCallbackQueryId(): ?string
    {
        return self::prop($this->callbackQuery(), 'id');
    }

    /**
     * Returns the message of the update as a typed object.
     *
     * Covers message-like updates and the message a callback query is attached to.
     * Fields without a concrete Types class are plain arrays (see ObjectHydrator).
     *
     * @return Message|null The message, or null when the update carries none.
     * @throws HydrationException If the payload does not match the Message type.
     */
    public function getMessage(): ?Message
    {
        return $this->typed('message', Message::class, $this->message() ?? self::prop($this->callbackQuery(), 'message'));
    }

    /**
     * Returns the user who triggered the update as a typed object.
     *
     * @return User|null The user, or null for updates without one.
     * @throws HydrationException If the payload does not match the User type.
     */
    public function getFrom(): ?User
    {
        return $this->typed('from', User::class, $this->fromUser());
    }

    /**
     * Returns the chat of the update's message as a typed object.
     *
     * @return Chat|null The chat, or null when the update has no message.
     * @throws HydrationException If the payload does not match the Chat type.
     */
    public function getChat(): ?Chat
    {
        $message = $this->message() ?? self::prop($this->callbackQuery(), 'message');

        return $this->typed('chat', Chat::class, self::prop($message, 'chat'));
    }

    /**
     * Tells whether the text starts with a "/command" (Telegram convention only, not the Router prefixes:
     * for those use Context::command()).
     *
     * @return bool True if the text starts with a "/command".
     */
    public function isCommand(): bool
    {
        return $this->getCommand() !== null;
    }

    /**
     * Returns the command name without "/" and without "@botname" (e.g. "/start@MyBot hi" gives "start").
     *
     * Only "/" is recognised. A Router configured with other prefixes (".", "#") routes on more than that:
     * Context::command() gives the command the Router sees, and is what handlers and middleware should use.
     *
     * @return string|null The command name, or null.
     */
    public function getCommand(): ?string
    {
        $text = $this->getText();
        if ($text === null || !preg_match('#^/([a-zA-Z0-9_]+)(?:@\S+)?#', $text, $matches)) {
            return null;
        }

        return $matches[1];
    }

    /**
     * Returns the text after the command (e.g. "/start hello world" gives "hello world"), or null when there is none.
     *
     * @return string|null The arguments, or null.
     */
    public function getCommandArgs(): ?string
    {
        $text = $this->getText();
        if ($text === null || $this->getCommand() === null) {
            return null;
        }

        $spacePos = strpos($text, ' ');

        return $spacePos === false ? null : ltrim(substr($text, $spacePos + 1));
    }

    /**
     * Tells whether the update comes from a group or supergroup.
     *
     * @return bool True for group and supergroup chats.
     */
    public function isGroupChat(): bool
    {
        $chatType = self::prop(self::prop($this->message(), 'chat'), 'type')
            ?? self::prop(self::prop(self::prop($this->callbackQuery(), 'message'), 'chat'), 'type');

        return in_array($chatType, ['group', 'supergroup'], true);
    }

    /**
     * Returns the message object of message-like updates (message, edited, channel post, guest message).
     *
     * @return \stdClass|null The message object, or null.
     */
    private function message(): ?\stdClass
    {
        return $this->raw->message
            ?? $this->raw->edited_message
            ?? $this->raw->channel_post
            ?? $this->raw->edited_channel_post
            ?? $this->raw->guest_message // same Message shape; reply with answerGuestQuery(), not sendMessage()
            ?? null;
    }

    /**
     * Returns the callback_query object, if the update has one.
     *
     * @return \stdClass|null The callback query object, or null.
     */
    private function callbackQuery(): ?\stdClass
    {
        return $this->raw->callback_query ?? null;
    }

    /**
     * Returns the "from" user of whichever update type carries one (poll_answer uses "user").
     *
     * @return \stdClass|null The user object, or null.
     */
    private function fromUser(): ?\stdClass
    {
        return self::prop($this->message(), 'from')
            ?? self::prop($this->callbackQuery(), 'from')
            ?? self::prop(self::prop($this->raw, 'inline_query'), 'from')
            ?? self::prop(self::prop($this->raw, 'widget_query'), 'from')
            ?? self::prop(self::prop($this->raw, 'shared_widget_query'), 'from')
            ?? self::prop(self::prop($this->raw, 'my_chat_member'), 'from')
            ?? self::prop(self::prop($this->raw, 'chat_member'), 'from')
            ?? self::prop(self::prop($this->raw, 'chat_join_request'), 'from')
            ?? self::prop(self::prop($this->raw, 'shipping_query'), 'from')
            ?? self::prop(self::prop($this->raw, 'pre_checkout_query'), 'from')
            ?? self::prop(self::prop($this->raw, 'poll_answer'), 'user');
    }

    /**
     * Hydrates a raw object once and remembers the result.
     *
     * @template T of object
     * @param string $key Cache key.
     * @param class-string<T> $class Types class to build.
     * @param \stdClass|null $raw Raw object, or null when the update does not have it.
     * @return T|null The typed object, or null when $raw is null.
     * @throws HydrationException If the payload does not match $class.
     */
    private function typed(string $key, string $class, ?\stdClass $raw): ?object
    {
        if ($raw === null) {
            return null;
        }

        $cached = $this->typed[$key] ?? null;
        if ($cached instanceof $class) {
            return $cached;
        }

        $object = ObjectHydrator::hydrate($class, $raw);
        $this->typed[$key] = $object;

        return $object;
    }

    /**
     * Reads a property that may be absent, from an object that may be null, without raising warnings.
     *
     * @param \stdClass|null $object Object to read from, or null.
     * @param string $name Property name.
     * @return mixed The property value, or null when absent.
     */
    private static function prop(?\stdClass $object, string $name): mixed
    {
        return $object->{$name} ?? null;
    }
}
