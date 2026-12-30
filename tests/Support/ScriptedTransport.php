<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Support;

use Bazzastyle\BazzaBot\Http\HttpTransport;

/**
 * Test double for the transport: answers each Bot API method from a script, one entry per attempt, and counts
 * the attempts. When the script of a method runs out, the last entry is repeated.
 */
final class ScriptedTransport implements HttpTransport
{
    /** @var array<string, int> Attempts made so far, per method. */
    public array $attempts = [];

    /** @var array<string, list<array{0: string, 1: int, 2: string|null}>> */
    private array $script = [];

    /**
     * Queues an answer for a method.
     *
     * @param string $method Bot API method name.
     * @param string $body Response body ("" for none).
     * @param int $status HTTP status.
     * @param string|null $error Transport error, as curl would report it.
     */
    public function on(string $method, string $body, int $status = 200, ?string $error = null): self
    {
        $this->script[$method][] = [$body, $status, $error];

        return $this;
    }

    /** Queues a successful answer. */
    public function ok(string $method, mixed $result = true): self
    {
        return $this->on($method, (string) json_encode(['ok' => true, 'result' => $result]));
    }

    /** Queues a transport failure (no answer at all). */
    public function networkError(string $method): self
    {
        return $this->on($method, '', 0, 'Connection reset by peer');
    }

    /** Queues a 429 with the given retry_after. */
    public function rateLimited(string $method, int $retryAfter): self
    {
        return $this->on($method, (string) json_encode([
            'ok' => false,
            'error_code' => 429,
            'description' => 'Too Many Requests: retry after ' . $retryAfter,
            'parameters' => ['retry_after' => $retryAfter],
        ]), 429);
    }

    public function send(
        string $url,
        string $method,
        array $params,
        array $fields,
        int $timeoutSeconds,
        int $connectTimeoutSeconds,
    ): array {
        $n = $this->attempts[$method] = ($this->attempts[$method] ?? 0) + 1;
        $script = $this->script[$method] ?? [['{"ok":true,"result":true}', 200, null]];

        return $script[min($n, count($script)) - 1];
    }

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
}
