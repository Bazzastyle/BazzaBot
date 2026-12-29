<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Http;

/** The real transport: cURL for single requests, CurlMultiPool for concurrent ones. */
final class CurlTransport implements HttpTransport
{
    /**
     * @param CurlMultiPool $pool Concurrency engine used by sendMany().
     */
    public function __construct(private readonly CurlMultiPool $pool = new CurlMultiPool())
    {
    }

    /**
     * Performs one blocking cURL request.
     *
     * @param non-empty-string $url Full method URL, including the token.
     * @param string $method Bot API method name (unused: the URL already carries it).
     * @param array<string, mixed> $params Parameters as passed by the caller (unused).
     * @param array<string, mixed> $fields Parameters normalised for multipart/form-data.
     * @param int $timeoutSeconds Total timeout of the request.
     * @param int $connectTimeoutSeconds Connection timeout of the request.
     * @return array{0: string, 1: int, 2: string|null} [body, HTTP status, cURL error or null]
     */
    public function send(
        string $url,
        string $method,
        array $params,
        array $fields,
        int $timeoutSeconds,
        int $connectTimeoutSeconds,
    ): array {
        $handle = $this->createHandle($url, $fields, $timeoutSeconds, $connectTimeoutSeconds);
        $body = curl_exec($handle);
        $error = curl_error($handle) ?: null;
        $httpCode = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        // No curl_close(): it has had no effect since PHP 8.0 (the handle is freed when it goes out of
        // scope) and it is deprecated since PHP 8.5.

        return [is_string($body) ? $body : '', $httpCode, $error];
    }

    /**
     * Performs many cURL requests concurrently through the pool.
     *
     * @param iterable<string, callable(): array{url: non-empty-string, method: string, params: array<string, mixed>, fields: array<string, mixed>, timeout: int}> $requests
     *        Keyed by a caller-chosen id; each callable describes one request.
     * @param int $connectTimeoutSeconds Connection timeout of each request.
     * @return array<string, array{response: string|null, error: string|null, httpCode: int}> Keyed by the same ids.
     */
    public function sendMany(iterable $requests, int $connectTimeoutSeconds): array
    {
        $factories = (function () use ($requests, $connectTimeoutSeconds) {
            foreach ($requests as $id => $describe) {
                yield $id => function () use ($describe, $connectTimeoutSeconds): \CurlHandle {
                    $request = $describe();

                    return $this->createHandle($request['url'], $request['fields'], $request['timeout'], $connectTimeoutSeconds);
                };
            }
        })();

        return $this->pool->execute($factories);
    }

    /**
     * Creates a configured cURL handle for a multipart POST.
     *
     * @param non-empty-string $url Full method URL, including the token.
     * @param array<string, mixed> $fields Parameters normalised for multipart/form-data.
     * @param int $timeoutSeconds Total timeout of the request.
     * @param int $connectTimeoutSeconds Connection timeout of the request.
     * @return \CurlHandle A cURL handle ready to be executed.
     */
    private function createHandle(string $url, array $fields, int $timeoutSeconds, int $connectTimeoutSeconds): \CurlHandle
    {
        $handle = curl_init();
        curl_setopt_array($handle, [
            CURLOPT_URL => $url,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $fields,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => $connectTimeoutSeconds,
            CURLOPT_TIMEOUT => $timeoutSeconds,
        ]);

        return $handle;
    }
}
