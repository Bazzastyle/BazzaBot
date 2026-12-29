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

    /**
     * @param string $token Bot token (never logged).
     * @param RateLimiterInterface $rateLimiter Limiter applied to every outgoing request.
     * @param LoggerInterface|null $logger PSR-3 logger; null disables logging.
     * @param string $apiEndpoint Base URL, ending with "/bot".
     * @param int $timeoutSeconds Total timeout of a single request.
     * @param int $connectTimeoutSeconds Connection timeout of a single request.
     * @param int $maxRetries Retries after a network error or a 429 before giving up.
     * @param CurlMultiPool $pool Concurrency engine used by callMany()/broadcast().
     */
    public function __construct(
        private readonly string $token,
        private readonly RateLimiterInterface $rateLimiter,
        private readonly ?LoggerInterface $logger = null,
        private readonly string $apiEndpoint = 'https://api.telegram.org/bot',
        private readonly int $timeoutSeconds = 30,
        private readonly int $connectTimeoutSeconds = 10,
        private readonly int $maxRetries = 2,
        private readonly CurlMultiPool $pool = new CurlMultiPool(),
    ) {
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
     * Waits on the rate limiter, retries on network errors and on 429 (honouring
     * retry_after), and logs API errors. A non-ok answer is returned, not thrown.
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

            [$body, , $curlError] = $this->executeRequest($method, $params);

            if ($curlError !== null) {
                $this->logger()->error('Telegram HTTP request failed', [
                    'method' => $method,
                    'error' => $curlError,
                    'attempt' => $attempt,
                ]);

                if ($attempt > $this->maxRetries) {
                    return new TelegramResponse(false, null, null, $curlError);
                }

                usleep(200_000 * $attempt);
                continue;
            }

            $response = TelegramResponse::fromJson($body);
            $this->rateLimiter->onResponse($chatId, $response);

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
            }

            return $response;
        }
    }

    /**
     * Magic shortcut for call(), usable only as $client->method(['param' => ...]).
     *
     * PHP does not forward named-argument names through __call(), so any other
     * calling convention is rejected.
     *
     * @param string $name Bot API method name.
     * @param array<int, mixed> $arguments Either empty or a single associative array.
     * @return TelegramResponse Telegram's response.
     * @throws \BadMethodCallException If the arguments cannot be mapped to parameters.
     * @throws RateLimitExceededException If Telegram keeps answering 429 beyond the retry budget.
     * @throws \JsonException If a parameter cannot be JSON-encoded.
     */
    public function __call(string $name, array $arguments): TelegramResponse
    {
        if (count($arguments) === 0) {
            return $this->call($name, []);
        }

        if (count($arguments) === 1 && is_array($arguments[0])) {
            return $this->call($name, $arguments[0]);
        }

        throw new \BadMethodCallException(sprintf(
            'Cannot resolve arguments for magic call to "%s()": PHP does not forward named-argument '
            . 'names through __call(). Use $client->call(\'%s\', [...]) with an explicit associative array instead.',
            $name,
            $name,
        ));
    }

    /**
     * Sends many requests concurrently through the CurlMultiPool.
     *
     * Each request is paced by the rate limiter before being queued. Failures are
     * returned as failed responses, never thrown.
     *
     * @param array<string, array{method: string, params?: array<string, mixed>}> $requests Keyed by a logical id.
     * @return array<string, TelegramResponse> Responses keyed by the same ids.
     * @throws \JsonException If a parameter cannot be JSON-encoded.
     */
    public function callMany(array $requests): array
    {
        $factories = (function () use ($requests) {
            foreach ($requests as $id => $request) {
                $method = $request['method'];
                $params = $request['params'] ?? [];
                $chatId = $this->extractChatId($params);
                $isGroup = $this->isGroupChat($chatId);
                $this->rateLimiter->acquire($chatId, $isGroup);

                yield (string) $id => fn (): \CurlHandle => $this->createHandle($method, $params);
            }
        })();

        $raw = $this->pool->execute($factories);

        $responses = [];
        foreach ($requests as $id => $request) {
            $id = (string) $id;
            $entry = $raw[$id] ?? null;

            if ($entry === null || $entry['error'] !== null || $entry['response'] === null) {
                $responses[$id] = new TelegramResponse(false, null, null, $entry['error'] ?? 'No response received');
                continue;
            }

            $response = TelegramResponse::fromJson($entry['response']);
            $chatId = $this->extractChatId($request['params'] ?? []);
            $this->rateLimiter->onResponse($chatId, $response);

            if (!$response->ok) {
                $this->logger()->warning('Telegram API returned an error (bulk)', [
                    'method' => $request['method'],
                    'error_code' => $response->errorCode,
                    'description' => $response->description,
                ]);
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
     * Performs one blocking request.
     *
     * @param string $method Bot API method name.
     * @param array<string, mixed> $params Method parameters.
     * @return array{0: string, 1: int, 2: string|null} [body, HTTP status, cURL error or null]
     * @throws \JsonException If a parameter cannot be JSON-encoded.
     */
    private function executeRequest(string $method, array $params): array
    {
        $handle = $this->createHandle($method, $params);
        $body = curl_exec($handle);
        $error = curl_error($handle) ?: null;
        $httpCode = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        curl_close($handle);

        return [$body !== false ? $body : '', $httpCode, $error];
    }

    /**
     * Creates a configured cURL handle for a POST to the given method.
     *
     * @param string $method Bot API method name.
     * @param array<string, mixed> $params Method parameters.
     * @return \CurlHandle A cURL handle ready to be executed.
     * @throws \JsonException If a parameter cannot be JSON-encoded.
     */
    private function createHandle(string $method, array $params): \CurlHandle
    {
        $handle = curl_init();
        curl_setopt_array($handle, [
            CURLOPT_URL => $this->buildUrl($method),
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $this->normalizeParams($params),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeoutSeconds,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
        ]);

        return $handle;
    }

    /**
     * Builds the request URL. It contains the token and must never be logged.
     *
     * @param string $method Bot API method name.
     * @return string The full method URL, including the token.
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
