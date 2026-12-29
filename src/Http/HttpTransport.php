<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Http;

/**
 * How TelegramClient puts a request on the wire. CurlTransport is the real one; Testing\FakeTransport
 * lets handlers be tested without any network.
 *
 * A request is described by its URL (which contains the bot token and must never be logged), the Bot
 * API method name, the parameters as the caller gave them, and the same parameters already normalised
 * into multipart fields.
 */
interface HttpTransport
{
    /**
     * Performs one blocking request.
     *
     * @param non-empty-string $url Full method URL, including the token.
     * @param string $method Bot API method name.
     * @param array<string, mixed> $params Parameters as passed by the caller.
     * @param array<string, mixed> $fields Parameters normalised for multipart/form-data.
     * @param int $timeoutSeconds Total timeout of the request.
     * @param int $connectTimeoutSeconds Connection timeout of the request.
     * @return array{0: string, 1: int, 2: string|null} [body, HTTP status, transport error or null]
     */
    public function send(
        string $url,
        string $method,
        array $params,
        array $fields,
        int $timeoutSeconds,
        int $connectTimeoutSeconds,
    ): array;

    /**
     * Performs many requests concurrently and waits for all of them.
     *
     * Descriptions are produced lazily, one at a time, so that the caller can pace itself (rate
     * limiting) while the transport keeps its concurrency window full.
     *
     * @param iterable<string, callable(): array{url: non-empty-string, method: string, params: array<string, mixed>, fields: array<string, mixed>, timeout: int}> $requests
     *        Keyed by a caller-chosen id; each callable describes one request.
     * @param int $connectTimeoutSeconds Connection timeout of each request.
     * @return array<string, array{response: string|null, error: string|null, httpCode: int}> Keyed by the same ids.
     */
    public function sendMany(iterable $requests, int $connectTimeoutSeconds): array;
}
