<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Testing;

use Bazzastyle\BazzaBot\Http\{TelegramClient, TelegramResponse};
use Bazzastyle\BazzaBot\RateLimit\RateLimiterInterface;
use Bazzastyle\BazzaBot\Routing\{Context, Router};
use Bazzastyle\BazzaBot\Update\Update;
use PHPUnit\Framework\Assert;
use Psr\Log\{LoggerInterface, NullLogger};

/**
 * Test double for Telegram: a real TelegramClient wired to a FakeTransport, so handlers run unchanged
 * (same typed methods, same TelegramResponse) but nothing leaves the process.
 *
 *     $telegram = FakeTelegram::create();
 *     $telegram->reply('sendMessage', ['message_id' => 5, 'date' => 1, 'chat' => ['id' => 1, 'type' => 'private']]);
 *
 *     $telegram->dispatch($router, ['update_id' => 1, 'message' => [... 'text' => '/start']]);
 *
 *     $telegram->assertSent('sendMessage', ['chat_id' => 1, 'text' => 'Benvenuto']);
 *
 * Retries are off by default (no sleeping in tests) and there is no rate limiting.
 */
final class FakeTelegram
{
    /**
     * @param TelegramClient $client Client to give to handlers (also available through Context).
     * @param FakeTransport $transport The recording transport behind the client.
     */
    private function __construct(
        public readonly TelegramClient $client,
        public readonly FakeTransport $transport,
    ) {
    }

    /**
     * Builds a fake Telegram with a ready-to-use client.
     *
     * @param int $maxRetries Retry budget of the client; 0 keeps failures immediate.
     * @param LoggerInterface|null $logger Logger given to the client; null discards logs.
     * @return self The fake.
     */
    public static function create(int $maxRetries = 0, ?LoggerInterface $logger = null): self
    {
        $transport = new FakeTransport();
        $limiter = new class implements RateLimiterInterface {
            /**
             * Never waits: tests must not sleep.
             *
             * @param int|string|null $chatId Target chat (ignored).
             * @param bool $isGroup Whether the chat is a group (ignored).
             */
            public function acquire(int|string|null $chatId, bool $isGroup): void
            {
            }

            /**
             * Ignores Telegram's answers: there is no limiter state to update.
             *
             * @param int|string|null $chatId Chat the request was sent to (ignored).
             * @param TelegramResponse $response Telegram's answer (ignored).
             */
            public function onResponse(int|string|null $chatId, TelegramResponse $response): void
            {
            }
        };

        $client = new TelegramClient(
            'fake:token',
            $limiter,
            $logger ?? new NullLogger(),
            'https://fake.invalid/bot',
            maxRetries: $maxRetries,
            transport: $transport,
        );

        return new self($client, $transport);
    }

    /**
     * Makes the next call of a method succeed with the given result. Calls without a queued answer
     * succeed with `true`.
     *
     * @param string $method Bot API method name.
     * @param mixed $result The "result" payload.
     * @return self For chaining.
     * @throws \JsonException If the result cannot be JSON-encoded.
     */
    public function reply(string $method, mixed $result = true): self
    {
        $this->transport->queue($method, json_encode(['ok' => true, 'result' => $result], JSON_THROW_ON_ERROR));

        return $this;
    }

    /**
     * Makes the next call of a method fail the way Telegram does (HTTP status = error code).
     *
     * @param string $method Bot API method name.
     * @param int $errorCode Telegram error_code, e.g. 403.
     * @param string $description Telegram description, e.g. "Forbidden: bot was blocked by the user".
     * @param array<string, mixed>|null $parameters Extra data such as retry_after or migrate_to_chat_id.
     * @return self For chaining.
     * @throws \JsonException If the parameters cannot be JSON-encoded.
     */
    public function fail(string $method, int $errorCode, string $description, ?array $parameters = null): self
    {
        $payload = ['ok' => false, 'error_code' => $errorCode, 'description' => $description];
        if ($parameters !== null) {
            $payload['parameters'] = $parameters;
        }

        $this->transport->queue($method, json_encode($payload, JSON_THROW_ON_ERROR), $errorCode);

        return $this;
    }

    /**
     * Makes the next call of a method fail at network level (no answer at all).
     *
     * @param string $method Bot API method name.
     * @param string $message The error the transport reports.
     * @return self For chaining.
     */
    public function failNetwork(string $method, string $message = 'Could not resolve host'): self
    {
        $this->transport->queue($method, '', 0, $message);

        return $this;
    }

    /**
     * Returns what handlers sent so far.
     *
     * @param string|null $method Only this method, or every call when null.
     * @return array<int, array{method: string, params: array<string, mixed>}> The recorded calls, oldest first.
     */
    public function requests(?string $method = null): array
    {
        return $this->transport->requests($method);
    }

    /**
     * Asserts that a method was called, optionally with some parameters and a number of times.
     *
     * Only the listed parameters are compared (extra ones sent are fine); values are compared after
     * a JSON round trip, so Types objects and plain arrays are equivalent. Throws AssertionError,
     * reported by PHPUnit as a failure when it is running, and counted as an assertion when it passes.
     *
     * @param string $method Bot API method name.
     * @param array<string, mixed> $expected Parameters that at least one call must carry.
     * @param int|null $times Exact number of matching calls; null means "at least one".
     * @throws \AssertionError When no call matches and PHPUnit is not available (otherwise PHPUnit fails the test).
     */
    public function assertSent(string $method, array $expected = [], ?int $times = null): void
    {
        $wanted = self::plain($expected);
        $matching = array_filter(
            $this->requests($method),
            static function (array $request) use ($wanted): bool {
                foreach ($wanted as $key => $value) {
                    if (!array_key_exists($key, $request['params']) || $request['params'][$key] != $value) {
                        return false;
                    }
                }

                return true;
            },
        );

        $count = count($matching);
        $message = sprintf(
            'Expected %s() %s with %s, but it was %s. Sent: %s',
            $method,
            $times === null ? 'to be sent' : "to be sent {$times} time(s)",
            json_encode($wanted),
            $count === 0 ? 'not sent' : "sent {$count} time(s)",
            $this->summary(),
        );

        if (class_exists(Assert::class)) {
            $times === null
                ? Assert::assertGreaterThan(0, $count, $message)
                : Assert::assertSame($times, $count, $message);

            return;
        }

        if (($times === null && $count === 0) || ($times !== null && $count !== $times)) {
            throw new \AssertionError($message);
        }
    }

    /**
     * Asserts that nothing was sent (or nothing for a given method).
     *
     * @param string|null $method Bot API method name, or null for any call.
     * @throws \AssertionError When something was sent and PHPUnit is not available (otherwise PHPUnit fails the test).
     */
    public function assertNothingSent(?string $method = null): void
    {
        $message = sprintf('Expected nothing to be sent, but: %s', $this->summary());

        if (class_exists(Assert::class)) {
            Assert::assertSame([], $this->requests($method), $message);

            return;
        }

        if ($this->requests($method) !== []) {
            throw new \AssertionError($message);
        }
    }

    /**
     * Builds the Context a handler receives for an update.
     *
     * @param array<string, mixed>|string $update Update as an array or raw JSON; must hold update_id.
     * @param LoggerInterface|null $logger Logger available to the handler; null discards logs.
     * @return Context The context, bound to the fake client.
     * @throws \Bazzastyle\BazzaBot\Exception\InvalidUpdateException If the update has no update_id.
     * @throws \JsonException If an array update cannot be encoded.
     */
    public function context(array|string $update, ?LoggerInterface $logger = null): Context
    {
        $json = is_string($update) ? $update : json_encode($update, JSON_THROW_ON_ERROR);

        return new Context(Update::fromJson($json), $this->client, $logger ?? new NullLogger());
    }

    /**
     * Runs an update through a Router, exactly as the webhook or the polling runner would.
     *
     * @param Router $router Router with the handlers under test.
     * @param array<string, mixed>|string $update Update as an array or raw JSON.
     * @return Context The context after dispatch, to inspect attributes set by middleware.
     * @throws \Bazzastyle\BazzaBot\Exception\InvalidUpdateException If the update has no update_id.
     * @throws \JsonException If an array update cannot be encoded.
     * @throws \Throwable Whatever a middleware or handler throws.
     */
    public function dispatch(Router $router, array|string $update): Context
    {
        $context = $this->context($update);
        $router->dispatch($context);

        return $context;
    }

    /**
     * Describes what was sent, for failure messages.
     *
     * @return string One line per call, or "nothing".
     */
    private function summary(): string
    {
        $requests = $this->requests();
        if ($requests === []) {
            return 'nothing';
        }

        return implode('; ', array_map(
            static fn (array $r): string => $r['method'] . '(' . json_encode($r['params']) . ')',
            $requests,
        ));
    }

    /**
     * Converts expected values to plain data, the same way recorded parameters are.
     *
     * @param array<string, mixed> $values Expected parameters.
     * @return array<string, mixed> Plain data.
     */
    private static function plain(array $values): array
    {
        $out = [];
        foreach ($values as $key => $value) {
            $out[$key] = json_decode((string) json_encode($value), true);
        }

        return $out;
    }
}
