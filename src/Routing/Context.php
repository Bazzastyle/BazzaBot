<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Routing;

use Bazzastyle\BazzaBot\Http\TelegramClient;
use Bazzastyle\BazzaBot\Update\Update;
use Psr\Log\LoggerInterface;

/**
 * Carries the current Update through the middleware pipeline and into the
 * resolved handler. The attributes bag lets middleware pass data downstream
 * (e.g. a user record loaded from the database).
 */
final class Context
{
    /** @var array<string, mixed> Data passed between middleware and handlers. */
    private array $attributes = [];
    private bool $propagationStopped = false;

    /**
     * @param Update $update The update being processed.
     * @param TelegramClient $client Client to answer with.
     * @param LoggerInterface $logger Logger available to handlers.
     */
    public function __construct(
        public readonly Update $update,
        public readonly TelegramClient $client,
        public readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Stores a value in the attribute bag, e.g. to pass data from a middleware to the handler.
     *
     * @param string $key Attribute name.
     * @param mixed $value Attribute value.
     */
    public function set(string $key, mixed $value): void
    {
        $this->attributes[$key] = $value;
    }

    /**
     * Returns an attribute, or $default when it was never set (or is null).
     *
     * @param string $key Attribute name.
     * @param mixed $default Value returned when the attribute is not set.
     * @return mixed The attribute value or $default.
     */
    public function get(string $key, mixed $default = null): mixed
    {
        return $this->attributes[$key] ?? $default;
    }

    /**
     * Tells whether an attribute was set, even if its value is null.
     *
     * @param string $key Attribute name.
     * @return bool True if the attribute was set.
     */
    public function has(string $key): bool
    {
        return array_key_exists($key, $this->attributes);
    }

    /**
     * Stops the middleware pipeline: no further middleware or the terminal
     * handler will run for this update.
     */
    public function stopPropagation(): void
    {
        $this->propagationStopped = true;
    }

    /**
     * Tells whether stopPropagation() was called.
     *
     * @return bool True if the pipeline was stopped.
     */
    public function isPropagationStopped(): bool
    {
        return $this->propagationStopped;
    }
}
