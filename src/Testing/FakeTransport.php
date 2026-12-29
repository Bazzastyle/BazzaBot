<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Testing;

use Bazzastyle\BazzaBot\Http\{HttpTransport, InputFile};

/**
 * A transport that never touches the network: it records every request and answers from a script.
 *
 * Usually driven through FakeTelegram; use it directly to build a TelegramClient with custom settings.
 */
final class FakeTransport implements HttpTransport
{
    /** @var array<int, array{method: string, params: array<string, mixed>}> */
    private array $requests = [];

    /** @var array<string, array<int, array{body: string, status: int, error: string|null}>> */
    private array $queues = [];

    /**
     * Queues the next answer for a method; queued answers are served in order, then the default (ok, true).
     *
     * @param string $method Bot API method name.
     * @param string $body Raw response body.
     * @param int $status HTTP status.
     * @param string|null $error Transport error (as cURL would report it); the body is then ignored.
     */
    public function queue(string $method, string $body, int $status = 200, ?string $error = null): void
    {
        $this->queues[$method][] = ['body' => $body, 'status' => $status, 'error' => $error];
    }

    /**
     * Returns what was sent so far, oldest first. Parameters are normalised: Types objects become
     * arrays, so they compare structurally; InputFile values are kept as objects.
     *
     * @param string|null $method Only the requests for this method, or all when null.
     * @return array<int, array{method: string, params: array<string, mixed>}> The recorded requests.
     */
    public function requests(?string $method = null): array
    {
        if ($method === null) {
            return $this->requests;
        }

        return array_values(array_filter($this->requests, static fn (array $r): bool => $r['method'] === $method));
    }

    /**
     * Forgets the recorded requests and any queued answers.
     *
     */
    public function reset(): void
    {
        $this->requests = [];
        $this->queues = [];
    }

    /**
     * Records the request and answers from the script.
     *
     * @param non-empty-string $url Full method URL (ignored: it holds the token).
     * @param string $method Bot API method name.
     * @param array<string, mixed> $params Parameters as passed by the caller.
     * @param array<string, mixed> $fields Normalised multipart fields (ignored).
     * @param int $timeoutSeconds Total timeout (ignored).
     * @param int $connectTimeoutSeconds Connection timeout (ignored).
     * @return array{0: string, 1: int, 2: string|null} [body, HTTP status, transport error or null]
     */
    public function send(
        string $url,
        string $method,
        array $params,
        array $fields,
        int $timeoutSeconds,
        int $connectTimeoutSeconds,
    ): array {
        $this->requests[] = ['method' => $method, 'params' => self::normalise($params)];

        $queue = $this->queues[$method] ?? [];
        $next = array_shift($queue) ?? ['body' => '{"ok":true,"result":true}', 'status' => 200, 'error' => null];
        $this->queues[$method] = $queue;

        return $next['error'] !== null ? ['', 0, $next['error']] : [$next['body'], $next['status'], null];
    }

    /**
     * Answers every request of a bulk call, in order.
     *
     * @param iterable<string, callable(): array{url: non-empty-string, method: string, params: array<string, mixed>, fields: array<string, mixed>, timeout: int}> $requests
     *        Keyed by a caller-chosen id; each callable describes one request.
     * @param int $connectTimeoutSeconds Connection timeout (ignored).
     * @return array<string, array{response: string|null, error: string|null, httpCode: int}> Keyed by the same ids.
     */
    public function sendMany(iterable $requests, int $connectTimeoutSeconds): array
    {
        $results = [];
        foreach ($requests as $id => $describe) {
            $request = $describe();
            [$body, $status, $error] = $this->send($request['url'], $request['method'], $request['params'], $request['fields'], $request['timeout'], $connectTimeoutSeconds);
            $results[(string) $id] = ['response' => $body !== '' ? $body : null, 'error' => $error, 'httpCode' => $status];
        }

        return $results;
    }

    /**
     * Turns parameters into plain data (what a JSON round trip gives), keeping InputFile as it is.
     *
     * @param array<string, mixed> $params Parameters as passed by the caller.
     * @return array<string, mixed> The normalised parameters.
     */
    private static function normalise(array $params): array
    {
        $out = [];
        foreach ($params as $key => $value) {
            $out[$key] = $value instanceof InputFile ? $value : json_decode((string) json_encode($value), true);
        }

        return $out;
    }
}
