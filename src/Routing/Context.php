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

    /** @var array{name: string, arguments: string, prefix: string}|null What the Router found; meaningful only once $commandResolved. */
    private ?array $commandMatch = null;
    private bool $commandResolved = false;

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
     * Returns the command this update triggers, according to the prefixes the Router was configured with.
     *
     * With `new Router(['/', '.'])` both "/ban x" and ".ban x" give "ban". Unlike Update::getCommand(), which only
     * knows Telegram's own "/command", this is what the Router will actually route on, and it is already available
     * to middleware. A context that did not go through a Router falls back to Update::getCommand().
     *
     * @return string|null The lower-case command name without prefix and "@botname", or null when the text is not a command.
     */
    public function command(): ?string
    {
        if ($this->commandResolved) {
            return $this->commandMatch['name'] ?? null;
        }

        return $this->update->getCommand();
    }

    /**
     * Returns the text after the command, trimmed ("" when there is none).
     *
     * @return string|null The arguments, or null when the update is not a command.
     */
    public function commandArguments(): ?string
    {
        if ($this->commandResolved) {
            return $this->commandMatch['arguments'] ?? null;
        }

        return $this->update->getCommand() === null ? null : ($this->update->getCommandArgs() ?? '');
    }

    /**
     * Returns the prefix that introduced the command ("/", ".", ...), as configured on the Router.
     *
     * @return string|null The prefix, or null when the update is not a command or no Router matched it.
     */
    public function commandPrefix(): ?string
    {
        return $this->commandMatch['prefix'] ?? null;
    }

    /**
     * Records the command the Router found in the text. Called by Router::dispatch() before the middleware run.
     *
     * @internal
     * @param array{name: string, arguments: string, prefix: string}|null $match The match, or null when the text is not a command.
     */
    public function setCommandMatch(?array $match): void
    {
        $this->commandMatch = $match;
        $this->commandResolved = true;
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
