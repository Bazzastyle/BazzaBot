<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Http;

use Bazzastyle\BazzaBot\Exception\RateLimitExceededException;
use Bazzastyle\BazzaBot\RateLimit\RateLimiterInterface;
use Psr\Log\{LoggerInterface, NullLogger};

/**
 * Telegram Bot API client. GeneratedMethods provides one fully-typed method
 * per official Bot API method (see tools/generate-methods.php to refresh it
 * against a new API release); call()/__call() remain available as a
 * fallback for methods Telegram adds before the trait is regenerated. Object
 * parameters (reply_markup, entities, ...) accept either a Bazzastyle\
 * Telegram\Types\* value object (see tools/generate-types.php) or a plain
 * array — normalizeParams() JSON-encodes both the same way. Every outgoing
 * request goes through the injected RateLimiterInterface, and errors/
 * retries are logged via PSR-3. Concurrency for bulk operations is
 * delegated to CurlMultiPool.
 *
 * Never logs the full request URL: it contains the bot token.
 */
final class TelegramClient
{
    use GeneratedMethods;

    /** Extra seconds a long-poll request may last beyond the poll timeout asked of Telegram. */
    private const LONG_POLL_MARGIN_SECONDS = 10;

    /**
     * @param string $token Bot token (never logged).
     * @param RateLimiterInterface $rateLimiter Limiter applied to every outgoing request.
     * @param LoggerInterface|null $logger PSR-3 logger; null disables logging.
     * @param string $apiEndpoint Base URL, ending with "/bot".
     * @param int $timeoutSeconds Total timeout of a single request.
     * @param int $connectTimeoutSeconds Connection timeout of a single request.
     * @param int $maxRetries Retries after a network error, a 5xx or a 429 before giving up.
     * @param CurlMultiPool $pool Concurrency engine of the default cURL transport (ignored when $transport is given).
     * @param bool $retryServerErrors Whether 5xx answers are retried like network errors (see call()).
     * @param HttpTransport|null $transport How requests reach Telegram; null uses cURL. Testing\FakeTransport
     *        replaces it in tests.
     */
    public function __construct(
        private readonly string $token,
        private readonly RateLimiterInterface $rateLimiter,
        private readonly ?LoggerInterface $logger = null,
        private readonly string $apiEndpoint = 'https://api.telegram.org/bot',
        private readonly int $timeoutSeconds = 30,
        private readonly int $connectTimeoutSeconds = 10,
        private readonly int $maxRetries = 2,
        CurlMultiPool $pool = new CurlMultiPool(),
        private readonly bool $retryServerErrors = true,
        ?HttpTransport $transport = null,
    ) {
        $this->transport = $transport ?? new CurlTransport($pool);
    }

    private readonly HttpTransport $transport;

    /** @var (\Closure(int|string, int): void)|null */
    private ?\Closure $chatMigratedListener = null;

    /** @var (\Closure(int|string, TelegramResponse): void)|null */
    private ?\Closure $recipientUnreachableListener = null;

    /**
     * Registers a callback for groups upgraded to supergroups, and makes call() follow the migration.
     *
     * When Telegram answers with migrate_to_chat_id, the callback receives (old id, new id) so the caller
     * can update its storage, and call() repeats the request once with the new chat_id. Without a callback
     * the failed response is returned untouched. callMany()/broadcast() only notify: they do not
     * resend after a migration.
     *
     * @param \Closure|null $listener Called as fn(int|string $oldChatId, int $newChatId); null disables it.
     */
    public function onChatMigrated(?\Closure $listener): void
    {
        $this->chatMigratedListener = $listener;
    }

    /**
     * Registers a callback for recipients that can no longer be reached (bot blocked, chat gone).
     *
     * Called from call(), callMany() and broadcast() with the chat id and the failed response; use it
     * to mark the chat inactive. A listener that throws is logged and ignored.
     *
     * @param \Closure|null $listener Called as fn(int|string $chatId, TelegramResponse $response); null disables it.
     */
    public function onRecipientUnreachable(?\Closure $listener): void
    {
        $this->recipientUnreachableListener = $listener;
    }

    /**
     * Returns the configured logger, or a NullLogger when none was provided.
     *
     * @return LoggerInterface The configured logger or a NullLogger.
     */
    private function logger(): LoggerInterface
    {
        return $this->logger ?? new NullLogger();
    }

    // -- Generic API coverage -------------------------------------------------

    /**
     * Calls any Bot API method by name.
     *
     * Waits on the rate limiter, retries on network errors, on 5xx answers and on 429 (honouring
     * retry_after), and logs API errors. A non-ok answer is returned, not thrown.
     *
     * A 5xx normally means the request was not processed, but a gateway timeout (502/504) can in rare
     * cases hide a message that was in fact delivered: with retries enabled it may then be sent twice.
     * Pass retryServerErrors: false to the constructor to avoid that trade-off.
     *
     * When onChatMigrated() is set and Telegram reports migrate_to_chat_id, the call is repeated once
     * against the new chat; onRecipientUnreachable() is notified about blocked or vanished chats.
     *
     * @param string $method Bot API method name, e.g. "sendMessage".
     * @param array<string, mixed> $params Method parameters; Types objects, arrays and InputFile are accepted.
     * @return TelegramResponse Telegram's response; a failed one for API errors and exhausted network retries.
     * @throws RateLimitExceededException If Telegram keeps answering 429 beyond the retry budget.
     * @throws \JsonException If a parameter cannot be JSON-encoded.
     */
    public function call(string $method, array $params = []): TelegramResponse
    {
        $chatId = $this->extractChatId($params);
        $isGroup = $this->isGroupChat($chatId);

        $attempt = 0;
        while (true) {
            $attempt++;
            $this->rateLimiter->acquire($chatId, $isGroup);

            [$body, $httpStatus, $curlError] = $this->executeRequest($method, $params);

            if ($curlError !== null) {
                $this->logger()->error('Telegram HTTP request failed', [
                    'method' => $method,
                    'error' => $curlError,
                    'attempt' => $attempt,
                ]);

                if ($attempt > $this->maxRetries) {
                    return new TelegramResponse(false, null, null, $curlError, null, $method);
                }

                usleep(200_000 * $attempt);
                continue;
            }

            $response = TelegramResponse::fromJson($body, $method);
            $this->rateLimiter->onResponse($chatId, $response);

            if ($this->retryServerErrors && $this->isServerError($response, $httpStatus)) {
                $this->logger()->warning('Telegram server error', [
                    'method' => $method,
                    'http_status' => $httpStatus,
                    'error_code' => $response->errorCode,
                    'attempt' => $attempt,
                ]);

                if ($attempt <= $this->maxRetries) {
                    usleep(500_000 * $attempt);
                    continue;
                }

                return $response;
            }

            if ($response->isRateLimited()) {
                if ($attempt > $this->maxRetries) {
                    throw new RateLimitExceededException($chatId ?? 'n/a', $attempt, $response->getRetryAfter() ?? 0);
                }

                $this->logger()->warning('Telegram rate limit hit, retrying', [
                    'method' => $method,
                    'retry_after' => $response->getRetryAfter(),
                    'attempt' => $attempt,
                ]);

                if ($chatId === null) {
                    // No chat-scoped bucket will pace the retry for us; wait explicitly.
                    usleep((int) (($response->getRetryAfter() ?? 1) * 1_000_000));
                }

                continue;
            }

            if (!$response->ok) {
                $this->logger()->warning('Telegram API returned an error', [
                    'method' => $method,
                    'error_code' => $response->errorCode,
                    'description' => $response->description,
                ]);

                $newChatId = $response->getMigrateToChatId();
                $migrated = $this->chatMigratedListener;
                if ($newChatId !== null && $chatId !== null && $migrated !== null) {
                    $this->notify(fn () => $migrated($chatId, $newChatId), 'chat migrated');

                    return $this->call($method, ['chat_id' => $newChatId] + $params);
                }

                $this->notifyUnreachable($chatId, $response);
            }

            return $response;
        }
    }

    /**
     * Tells the unreachable-recipient listener about a permanently failed chat, if one is registered.
     *
     * @param int|string|null $chatId Chat the request was addressed to; null means nothing to report.
     * @param TelegramResponse $response The failed response.
     */
    private function notifyUnreachable(int|string|null $chatId, TelegramResponse $response): void
    {
        $listener = $this->recipientUnreachableListener;
        if ($chatId === null || $listener === null || !$response->isRecipientUnreachable()) {
            return;
        }

        $this->notify(fn () => $listener($chatId, $response), 'recipient unreachable');
    }

    /**
     * Runs a user callback, logging instead of propagating anything it throws.
     *
     * @param \Closure(): void $callback The listener invocation.
     * @param string $what Short name of the event, for the log message.
     */
    private function notify(\Closure $callback, string $what): void
    {
        try {
            $callback();
        } catch (\Throwable $e) {
            $this->logger()->error('Listener failed: ' . $what, ['exception' => $e]);
        }
    }

    /**
     * Magic shortcut for call(), for methods that are not generated yet.
     *
     * Named arguments work as they do on the generated methods: `$client->someNewMethod(chat_id: $id, flag: true)`.
     * A single associative array is accepted as well: `$client->someNewMethod(['chat_id' => $id])`.
     * Positional arguments are rejected, because without a generated signature there is no name to give them.
     *
     * @param string $name Bot API method name.
     * @param array<int|string, mixed> $arguments Named arguments, or a single associative array, or nothing.
     * @return TelegramResponse Telegram's response.
     * @throws \BadMethodCallException If the arguments cannot be mapped to parameter names.
     * @throws RateLimitExceededException If Telegram keeps answering 429 beyond the retry budget.
     * @throws \JsonException If a parameter cannot be JSON-encoded.
     */
    public function __call(string $name, array $arguments): TelegramResponse
    {
        if (count($arguments) === 0) {
            return $this->call($name, []);
        }

        if (count($arguments) === 1 && array_key_exists(0, $arguments) && is_array($arguments[0])) {
            return $this->call($name, $arguments[0]);
        }

        $params = [];
        foreach ($arguments as $key => $value) {
            if (!is_string($key)) {
                throw new \BadMethodCallException(sprintf(
                    'Cannot resolve arguments for magic call to "%s()": it has no generated signature, so every argument '
                    . 'must be named, e.g. $client->%s(chat_id: $id), or given as one associative array.',
                    $name,
                    $name,
                ));
            }

            $params[$key] = $value;
        }

        return $this->call($name, $params);
    }

    /**
     * Sends many requests concurrently through the transport.
     *
     * Each request is paced by the rate limiter before being queued. Failures are
     * returned as failed responses, never thrown.
     *
     * Like call(), only the requests that failed are sent again, up to maxRetries more rounds, never the ones
     * that succeeded or got a definitive API error (a 4xx): network errors (200 ms x attempt), 5xx answers
     * (500 ms x attempt, unless retryServerErrors is false) and 429 (retry_after; the rate limiter holds the
     * chat back, requests without a chat wait here). The same caveat as call() applies: a timeout or a gateway
     * error can hide a request that was in fact processed, which is then sent twice. A request still failing
     * after the last round is returned as a failed response, not thrown.
     *
     * @param array<string, array{method: string, params?: array<string, mixed>}> $requests Keyed by a logical id.
     * @return array<string, TelegramResponse> Responses keyed by the same ids.
     * @throws \JsonException If a parameter cannot be JSON-encoded.
     */
    public function callMany(array $requests): array
    {
        $raw = [];
        $pending = $requests;
        $attempt = 0;
        while ($pending !== []) {
            $attempt++;
            $retry = [];
            $waitMicros = 0;
            foreach ($this->sendBatch($pending) as $id => $entry) {
                $raw[$id] = $entry;
                if ($attempt > $this->maxRetries) {
                    continue;
                }

                $request = $pending[$id];
                $kind = $this->retryKind($entry, $request['method']);
                if ($kind === null) {
                    continue;
                }

                $retry[$id] = $request;
                $this->logger()->warning('Telegram request failed (bulk), retrying', [
                    'method' => $request['method'],
                    'reason' => $kind,
                    'http_status' => $entry['httpCode'],
                    'attempt' => $attempt,
                ]);

                $waitMicros = max($waitMicros, match ($kind) {
                    'network' => 200_000 * $attempt,
                    'server' => 500_000 * $attempt,
                    default => $this->rateLimitDelayMicros($entry, $request),
                });
            }

            if ($retry !== []) {
                usleep($waitMicros);
            }
            $pending = $retry;
        }

        $responses = [];
        foreach ($requests as $id => $request) {
            $id = (string) $id;
            $entry = $raw[$id] ?? null;

            if ($entry === null || $entry['error'] !== null || $entry['response'] === null) {
                $responses[$id] = new TelegramResponse(false, null, null, $entry['error'] ?? 'No response received', null, $request['method']);
                continue;
            }

            $response = TelegramResponse::fromJson($entry['response'], $request['method']);
            $chatId = $this->extractChatId($request['params'] ?? []);
            $this->rateLimiter->onResponse($chatId, $response);

            if (!$response->ok) {
                $this->logger()->warning('Telegram API returned an error (bulk)', [
                    'method' => $request['method'],
                    'error_code' => $response->errorCode,
                    'description' => $response->description,
                ]);

                $newChatId = $response->getMigrateToChatId();
                $migrated = $this->chatMigratedListener;
                if ($newChatId !== null && $chatId !== null && $migrated !== null) {
                    $this->notify(fn () => $migrated($chatId, $newChatId), 'chat migrated');
                }

                $this->notifyUnreachable($chatId, $response);
            }

            $responses[$id] = $response;
        }

        return $responses;
    }

    /**
     * Sends the same method to many chats concurrently.
     *
     * @param string $method Bot API method name.
     * @param array<int, int|string> $chatIds Recipient chats.
     * @param array<string, mixed> $paramsTemplate Parameters shared by every request (chat_id is added).
     * @return iterable<string, TelegramResponse> chat_id => response.
     * @throws \JsonException If a parameter cannot be JSON-encoded.
     */
    public function broadcast(string $method, array $chatIds, array $paramsTemplate = []): iterable
    {
        $requests = [];
        foreach ($chatIds as $chatId) {
            $requests[(string) $chatId] = [
                'method' => $method,
                'params' => array_merge(['chat_id' => $chatId], $paramsTemplate),
            ];
        }

        foreach ($this->callMany($requests) as $chatId => $response) {
            yield $chatId => $response;
        }
    }

    // -- Internals -------------------------------------------------------------

    /**
     * Paces and sends one round of bulk requests.
     *
     * @param array<string, array{method: string, params?: array<string, mixed>}> $requests Keyed by a logical id.
     * @return array<string, array{response: string|null, error: string|null, httpCode: int}> Keyed by the same ids.
     * @throws \JsonException If a parameter cannot be JSON-encoded.
     */
    private function sendBatch(array $requests): array
    {
        $factories = (function () use ($requests) {
            foreach ($requests as $id => $request) {
                $method = $request['method'];
                $params = $request['params'] ?? [];
                $chatId = $this->extractChatId($params);
                $isGroup = $this->isGroupChat($chatId);
                $this->rateLimiter->acquire($chatId, $isGroup);

                yield (string) $id => fn (): array => $this->describe($method, $params);
            }
        })();

        return $this->transport->sendMany($factories, $this->connectTimeoutSeconds);
    }

    /**
     * Says why a bulk transport result is worth sending again, if it is.
     *
     * @param array{response: string|null, error: string|null, httpCode: int} $entry Transport result.
     * @param string $method Bot API method that was sent.
     * @return 'network'|'server'|'rate'|null The reason, or null for a success or a definitive API error.
     */
    private function retryKind(array $entry, string $method): ?string
    {
        if ($entry['error'] !== null || $entry['response'] === null) {
            return 'network';
        }

        $response = TelegramResponse::fromJson($entry['response'], $method);
        if ($response->isRateLimited()) {
            return 'rate';
        }

        return $this->retryServerErrors && $this->isServerError($response, $entry['httpCode']) ? 'server' : null;
    }

    /**
     * Tells the rate limiter about a 429 and returns how long to wait before the next round.
     *
     * A request tied to a chat is paced by the limiter itself (it holds the chat back for retry_after when the
     * next round acquires it); one without a chat has nobody to do that, so the wait is explicit.
     *
     * @param array{response: string|null, error: string|null, httpCode: int} $entry Transport result of a 429.
     * @param array{method: string, params?: array<string, mixed>} $request The request that was rate limited.
     * @return int Microseconds to wait now.
     */
    private function rateLimitDelayMicros(array $entry, array $request): int
    {
        $response = TelegramResponse::fromJson((string) $entry['response'], $request['method']);
        $chatId = $this->extractChatId($request['params'] ?? []);
        $this->rateLimiter->onResponse($chatId, $response);

        return $chatId === null ? ($response->getRetryAfter() ?? 1) * 1_000_000 : 0;
    }

    /**
     * Tells whether an answer is a server error.
     *
     * A proxy or gateway may answer 502/504 with an HTML body: no error_code, but still a server error.
     *
     * @param TelegramResponse $response Parsed answer.
     * @param int $httpStatus HTTP status of the answer.
     * @return bool True for a 5xx.
     */
    private function isServerError(TelegramResponse $response, int $httpStatus): bool
    {
        return $response->isServerError() || ($httpStatus >= 500 && !$response->ok);
    }

    /**
     * Performs one blocking request through the transport.
     *
     * @param string $method Bot API method name.
     * @param array<string, mixed> $params Method parameters.
     * @return array{0: string, 1: int, 2: string|null} [body, HTTP status, transport error or null]
     * @throws \JsonException If a parameter cannot be JSON-encoded.
     */
    private function executeRequest(string $method, array $params): array
    {
        $request = $this->describe($method, $params);

        return $this->transport->send(
            $request['url'],
            $method,
            $params,
            $request['fields'],
            $request['timeout'],
            $this->connectTimeoutSeconds,
        );
    }

    /**
     * Describes one request for the transport: where to send it, what, and how long to wait.
     *
     * @param string $method Bot API method name.
     * @param array<string, mixed> $params Method parameters.
     * @return array{url: non-empty-string, method: string, params: array<string, mixed>, fields: array<string, mixed>, timeout: int}
     * @throws \JsonException If a parameter cannot be JSON-encoded.
     */
    private function describe(string $method, array $params): array
    {
        return [
            'url' => $this->buildUrl($method),
            'method' => $method,
            'params' => $params,
            'fields' => $this->normalizeParams($params),
            'timeout' => $this->timeoutFor($method, $params),
        ];
    }

    /**
     * Returns the total timeout of one request.
     *
     * A long poll (getUpdates with a timeout) is held open by Telegram for up to that
     * many seconds, so it needs more time than the poll itself. Without the margin, an
     * idle bot would hit a spurious cURL timeout at the very moment Telegram answers.
     *
     * @param string $method Bot API method name.
     * @param array<string, mixed> $params Method parameters.
     * @return int Timeout in seconds.
     */
    private function timeoutFor(string $method, array $params): int
    {
        if ($method !== 'getUpdates' || !isset($params['timeout'])) {
            return $this->timeoutSeconds;
        }

        return max($this->timeoutSeconds, (int) $params['timeout'] + self::LONG_POLL_MARGIN_SECONDS);
    }

    /**
     * Builds the request URL. It contains the token and must never be logged.
     *
     * @param string $method Bot API method name.
     * @return non-empty-string The full method URL, including the token.
     */
    private function buildUrl(string $method): string
    {
        return rtrim($this->apiEndpoint, '/') . $this->token . '/' . $method;
    }

    /**
     * Converts parameters into a multipart/form-data field array.
     *
     * Nulls are dropped, InputFile becomes a CURLFile, arrays and JsonSerializable
     * objects are JSON-encoded, booleans become "1"/"0". Multipart is used for
     * every call so that uploads and plain calls share one code path.
     *
     * @param array<string, mixed> $params Method parameters.
     * @return array<string, mixed>
     * @throws \JsonException If an array or object parameter cannot be JSON-encoded.
     */
    private function normalizeParams(array $params): array
    {
        $out = [];
        foreach ($params as $key => $value) {
            if ($value === null) {
                continue;
            }

            if ($value instanceof InputFile) {
                $out[$key] = $value->toCurlFile();
            } elseif (is_array($value) || $value instanceof \JsonSerializable) {
                // Types\* objects implement JsonSerializable: json_encode() calls
                // jsonSerialize() automatically, recursively for nested Types objects.
                $out[$key] = json_encode($value, JSON_THROW_ON_ERROR);
            } elseif (is_bool($value)) {
                $out[$key] = $value ? '1' : '0';
            } else {
                $out[$key] = (string) $value;
            }
        }

        return $out;
    }

    /**
     * Returns the chat_id parameter, if any, used for rate limiting.
     *
     * @param array<string, mixed> $params Method parameters.
     * @return int|string|null The chat id, or null when the call has none.
     */
    private function extractChatId(array $params): int|string|null
    {
        return $params['chat_id'] ?? null;
    }

    /**
     * Tells whether a chat id refers to a group (negative numeric ids); usernames count as non-group.
     *
     * @param int|string|null $chatId Chat id or username; null means no chat.
     * @return bool True for group and supergroup ids.
     */
    private function isGroupChat(int|string|null $chatId): bool
    {
        if ($chatId === null || (is_string($chatId) && !is_numeric($chatId))) {
            return false;
        }

        return (int) $chatId < 0;
    }
}
