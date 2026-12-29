<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Support;

/**
 * A fake Telegram Bot API for tests: a small event-loop HTTP server
 * (fake-telegram-server.php) on a free local port. Nothing ever leaves the machine.
 *
 * Tests queue the responses they want per method (status, body, delay) and read
 * back what the client actually sent. The server never blocks while a delayed
 * response is "sleeping", so concurrent requests (CurlMultiPool) really overlap.
 */
final class FakeTelegramServer
{
    /** @var resource|null */
    private $process;

    private function __construct(
        public readonly string $baseUrl,
        public readonly int $port,
        private readonly string $directory,
    ) {
    }

    /** Starts the server on a free port and waits until it accepts connections. */
    public static function start(): self
    {
        $directory = sys_get_temp_dir() . '/tgfw_fake_tg_' . uniqid('', true);
        mkdir($directory, 0775, true);

        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr((string) stream_socket_get_name($probe, false), strlen('127.0.0.1:'));
        fclose($probe);

        $server = new self('http://127.0.0.1:' . $port . '/bot', $port, $directory);

        $server->process = proc_open(
            [PhpBinary::path(), __DIR__ . '/fake-telegram-server.php', (string) $port, $directory],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            $directory,
        );

        for ($i = 0; $i < 100; $i++) {
            $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
            if ($socket !== false) {
                fclose($socket);

                return $server;
            }
            usleep(50_000);
        }

        $server->stop();
        throw new \RuntimeException('The fake Telegram server did not start');
    }

    /**
     * Queues the next response for a method; queued responses are served in order, then the default is used.
     *
     * @param string $method Bot API method name.
     * @param string $body Response body (usually JSON).
     * @param int $status HTTP status code.
     * @param int $delayMs How long the server waits before answering.
     */
    public function enqueue(string $method, string $body, int $status = 200, int $delayMs = 0): void
    {
        $file = $this->directory . '/queue_' . $method . '.json';
        $queue = is_file($file) ? json_decode((string) file_get_contents($file), true) : [];
        $queue[] = ['status' => $status, 'body' => $body, 'delay_ms' => $delayMs];
        file_put_contents($file, json_encode($queue));
    }

    /**
     * Queues a successful Bot API answer.
     *
     * @param string $method Bot API method name.
     * @param mixed $result The "result" payload.
     * @param int $delayMs How long the server waits before answering.
     */
    public function enqueueOk(string $method, mixed $result = true, int $delayMs = 0): void
    {
        $this->enqueue($method, json_encode(['ok' => true, 'result' => $result], JSON_THROW_ON_ERROR), 200, $delayMs);
    }

    /**
     * Queues a Bot API error answer.
     *
     * @param string $method Bot API method name.
     * @param int $errorCode Telegram error_code (also used as the HTTP status).
     * @param string $description Error description.
     * @param array<string, mixed>|null $parameters Extra data such as retry_after.
     */
    public function enqueueError(string $method, int $errorCode, string $description, ?array $parameters = null): void
    {
        $payload = ['ok' => false, 'error_code' => $errorCode, 'description' => $description];
        if ($parameters !== null) {
            $payload['parameters'] = $parameters;
        }

        $this->enqueue($method, json_encode($payload, JSON_THROW_ON_ERROR), $errorCode);
    }

    /**
     * Returns the requests received so far, oldest first.
     *
     * @param string|null $method Only the requests for this method, or all when null.
     * @return array<int, array{id: string, method: string, token: string, post: array<string, string>, files: array<string, array<string, mixed>>, at: float}>
     */
    public function requests(?string $method = null): array
    {
        $out = [];
        foreach ($this->events() as $event) {
            if ($event['type'] === 'start' && ($method === null || $event['method'] === $method)) {
                $out[] = $event;
            }
        }

        return $out;
    }

    /**
     * Returns, for every request, when it started and ended on the server.
     *
     * @return array<int, array{start: float, end: float}>
     */
    public function intervals(): array
    {
        $starts = [];
        $intervals = [];
        foreach ($this->events() as $event) {
            if ($event['type'] === 'start') {
                $starts[$event['id']] = $event['at'];
            } elseif (isset($starts[$event['id']])) {
                $intervals[] = ['start' => $starts[$event['id']], 'end' => $event['at']];
            }
        }

        return $intervals;
    }

    /**
     * Returns the largest number of requests the server was handling at the same time.
     *
     * @return int 0 when no request was received.
     */
    public function maxConcurrency(): int
    {
        $points = [];
        foreach ($this->intervals() as $interval) {
            $points[] = [$interval['start'], 1];
            $points[] = [$interval['end'], -1];
        }
        usort($points, static fn (array $a, array $b): int => $a[0] <=> $b[0] ?: $a[1] <=> $b[1]);

        $current = $max = 0;
        foreach ($points as [, $delta]) {
            $current += $delta;
            $max = max($max, $current);
        }

        return $max;
    }

    /**
     * Waits until every request that reached the server has also been answered.
     *
     * A client that gave up early (a timeout test) leaves its worker sleeping on the
     * server side; resetting while it is still busy would leak its late events into
     * the next test and starve that test of workers.
     *
     * @param float $maxSeconds Longest time to wait.
     */
    public function waitIdle(float $maxSeconds = 6.0): void
    {
        $deadline = microtime(true) + $maxSeconds;

        do {
            $open = [];
            foreach ($this->events() as $event) {
                if ($event['type'] === 'start') {
                    $open[$event['id']] = true;
                } else {
                    unset($open[$event['id']]);
                }
            }

            if ($open === []) {
                return;
            }
            usleep(50_000);
        } while (microtime(true) < $deadline);
    }

    /** Forgets queued responses and recorded requests. */
    public function reset(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }
    }

    /** Stops the server and removes its files. */
    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
            $this->process = null;
        }

        $this->reset();
        @rmdir($this->directory);
    }

    /** @return array<int, array<string, mixed>> */
    private function events(): array
    {
        $file = $this->directory . '/events.log';
        if (!is_file($file)) {
            return [];
        }

        $events = [];
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $events[] = json_decode($line, true);
        }

        return $events;
    }
}
