<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Routing;

use Bazzastyle\BazzaBot\Update\UpdateType;

/**
 * Minimal dispatcher (command, callback_data, update type, text/fallback)
 * fronted by an onion-style middleware pipeline. All registration happens
 * in userland (the consuming bot) — the framework core never scans the
 * filesystem for handlers.
 *
 * Command matching is independent of Update::isCommand()/getCommand() (which
 * only recognise Telegram's own "/command" bot_command entity): the Router
 * has its own configurable list of trigger symbols, so a bot can also route
 * on "." or "#" (or any other prefix) for plain-text pseudo-commands.
 */
final class Router
{
    /** @var array<string, callable(Context, string): void> */
    private array $commandHandlers = [];

    /** @var array<string, callable(Context): void> */
    private array $callbackHandlers = [];

    /** @var array<int, array{0: string, 1: callable(Context): void}> */
    private array $callbackPatternHandlers = [];

    /** @var array<string, callable(Context): void> keyed by UpdateType::value */
    private array $updateTypeHandlers = [];

    /** @var callable(Context): void|null */
    private $textHandler;

    /** @var callable(Context): void|null */
    private $fallbackHandler;

    /** @var MiddlewareInterface[] */
    private array $middlewares = [];

    private readonly string $commandPattern;
    private readonly string $prefixCharMask;

    /**
     * Compiles the command-matching pattern.
     *
     * @param array<int, string> $commandPrefixes Symbols that trigger command matching, e.g. ['/'] or ['/', '.', '#'].
     *        Empty entries are ignored; defaults to ['/'] when none remain.
     */
    public function __construct(array $commandPrefixes = ['/'])
    {
        $prefixes = array_values(array_unique(array_filter(
            $commandPrefixes,
            static fn (string $prefix): bool => $prefix !== '',
        )));

        if ($prefixes === []) {
            $prefixes = ['/'];
        }

        // Longest first, so a prefix that is itself a prefix of another
        // configured prefix (unlikely, but possible) never wins by accident.
        usort($prefixes, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        $alternation = implode('|', array_map(
            static fn (string $prefix): string => preg_quote($prefix, '#'),
            $prefixes,
        ));

        $this->commandPattern = '#^(?:' . $alternation . ')([a-zA-Z0-9_]+)(?:@\S+)?(?:\s+(.*))?$#su';
        $this->prefixCharMask = implode('', array_filter($prefixes, static fn (string $p): bool => strlen($p) === 1));
    }

    /**
     * Registers a handler for a command name, without its prefix (e.g. "ban").
     *
     * The same handler fires for every configured prefix. Names are case-insensitive.
     *
     * @param string $name Command name without prefix, e.g. "ban".
     * @param callable(Context, string): void $handler Receives the context and the raw text after the command name.
     * @return static This router, for chaining.
     */
    public function command(string $name, callable $handler): static
    {
        $this->commandHandlers[strtolower(ltrim($name, $this->prefixCharMask))] = $handler;

        return $this;
    }

    /**
     * Registers a handler for an exact callback_data value.
     *
     * @param string $exactData callback_data value to match exactly.
     * @param callable(Context): void $handler
     * @return static This router, for chaining.
     */
    public function callback(string $exactData, callable $handler): static
    {
        $this->callbackHandlers[$exactData] = $handler;

        return $this;
    }

    /**
     * Registers a handler for callback_data matching an fnmatch() pattern (e.g. "menu:*").
     *
     * Patterns are tried in registration order.
     *
     * @param string $pattern fnmatch() pattern, e.g. "menu:*".
     * @param callable(Context): void $handler
     * @return static This router, for chaining.
     */
    public function callbackPattern(string $pattern, callable $handler): static
    {
        $this->callbackPatternHandlers[] = [$pattern, $handler];

        return $this;
    }

    /**
     * Registers a handler for a whole update type (poll, my_chat_member, inline_query, ...).
     *
     * One handler per type; the last registration wins. Tried after command and
     * callback matching, before onText() and fallback().
     *
     * @param UpdateType $type Update type the handler is bound to.
     * @param callable(Context): void $handler
     * @return static This router, for chaining.
     */
    public function onUpdateType(UpdateType $type, callable $handler): static
    {
        $this->updateTypeHandlers[$type->value] = $handler;

        return $this;
    }

    /**
     * Registers the handler for text messages that no command, callback or update-type handler took.
     *
     * @param callable(Context): void $handler
     * @return static This router, for chaining.
     */
    public function onText(callable $handler): static
    {
        $this->textHandler = $handler;

        return $this;
    }

    /**
     * Registers the last-resort handler, used when nothing else matched.
     *
     * @param callable(Context): void $handler
     * @return static This router, for chaining.
     */
    public function fallback(callable $handler): static
    {
        $this->fallbackHandler = $handler;

        return $this;
    }

    /**
     * Appends a middleware to the pipeline; middlewares run in registration order.
     *
     * @param MiddlewareInterface $middleware Middleware appended to the pipeline.
     * @return static This router, for chaining.
     */
    public function middleware(MiddlewareInterface $middleware): static
    {
        $this->middlewares[] = $middleware;

        return $this;
    }

    /**
     * Runs the update through the middleware pipeline and then through routing.
     *
     * The pipeline stops as soon as Context::stopPropagation() is called.
     *
     * @param Context $context Context of the update to process.
     * @throws \Throwable Whatever a middleware or handler throws.
     */
    public function dispatch(Context $context): void
    {
        $terminal = function (Context $context): void {
            if (!$context->isPropagationStopped()) {
                $this->route($context);
            }
        };

        $chain = array_reduce(
            array_reverse($this->middlewares),
            static fn (\Closure $next, MiddlewareInterface $middleware): \Closure
                => static function (Context $context) use ($middleware, $next): void {
                    if (!$context->isPropagationStopped()) {
                        $middleware->process($context, $next);
                    }
                },
            $terminal,
        );

        $chain($context);
    }

    /**
     * Picks the first matching handler: command, exact callback, callback pattern, update type, text, fallback.
     *
     * @param Context $context Context of the update to route.
     * @throws \Throwable Whatever the matched handler throws.
     */
    private function route(Context $context): void
    {
        $update = $context->update;
        $text = $update->getText();

        if ($text !== null) {
            $match = $this->matchCommand($text);
            if ($match !== null && isset($this->commandHandlers[$match[0]])) {
                ($this->commandHandlers[$match[0]])($context, $match[1]);

                return;
            }
        }

        $callbackData = $update->getCallbackData();
        if ($callbackData !== null) {
            if (isset($this->callbackHandlers[$callbackData])) {
                ($this->callbackHandlers[$callbackData])($context);

                return;
            }

            foreach ($this->callbackPatternHandlers as [$pattern, $handler]) {
                if (fnmatch($pattern, $callbackData)) {
                    $handler($context);

                    return;
                }
            }
        }

        if (isset($this->updateTypeHandlers[$update->type->value])) {
            ($this->updateTypeHandlers[$update->type->value])($context);

            return;
        }

        if ($text !== null && $this->textHandler !== null) {
            ($this->textHandler)($context);

            return;
        }

        if ($this->fallbackHandler !== null) {
            ($this->fallbackHandler)($context);
        }
    }

    /**
     * Extracts the command name and its arguments from a text, if it starts with a configured prefix.
     *
     * @param string $text Message text or caption.
     * @return array{0: string, 1: string}|null [lowercase command name, trimmed raw arguments], or null if not a command.
     */
    private function matchCommand(string $text): ?array
    {
        if (!preg_match($this->commandPattern, $text, $matches)) {
            return null;
        }

        return [strtolower($matches[1]), isset($matches[2]) ? trim($matches[2]) : ''];
    }
}
