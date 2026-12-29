<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Unit\Http;

use Bazzastyle\BazzaBot\Http\CurlMultiPool;
use Bazzastyle\BazzaBot\Tests\Support\FakeTelegramServer;
use PHPUnit\Framework\TestCase;

final class CurlMultiPoolTest extends TestCase
{
    private static FakeTelegramServer $server;

    public static function setUpBeforeClass(): void
    {
        self::$server = FakeTelegramServer::start();
    }

    public static function tearDownAfterClass(): void
    {
        self::$server->waitIdle();
        self::$server->stop();
    }

    protected function setUp(): void
    {
        self::$server->waitIdle();
        self::$server->reset();
    }

    public function testNoRequestsMeansNoResults(): void
    {
        self::assertSame([], (new CurlMultiPool())->execute([]));
    }

    public function testResultsAreKeyedByTheCallerChosenId(): void
    {
        self::$server->enqueueOk('one', 'first');
        self::$server->enqueue('two', '{"ok":false}', 500);

        $results = (new CurlMultiPool())->execute([
            'chat-1' => fn (): \CurlHandle => $this->handle('one'),
            'chat-2' => fn (): \CurlHandle => $this->handle('two'),
        ]);

        self::assertSame(['chat-1', 'chat-2'], array_keys($results));
        self::assertSame(200, $results['chat-1']['httpCode']);
        self::assertSame('{"ok":true,"result":"first"}', $results['chat-1']['response']);
        self::assertNull($results['chat-1']['error']);
        self::assertSame(500, $results['chat-2']['httpCode'], 'an HTTP error is a result, not an exception');
        self::assertSame('{"ok":false}', $results['chat-2']['response']);
    }

    public function testRequestsRunConcurrently(): void
    {
        $started = microtime(true);
        $results = (new CurlMultiPool())->execute($this->factories(6, delayMs: 300));
        $elapsed = microtime(true) - $started;

        self::assertCount(6, $results);
        self::assertSame(6, self::$server->maxConcurrency(), 'with a window of 20 all six are in flight together');
        self::assertLessThan(1.2, $elapsed, 'sequentially this would take 1.8 s');
    }

    public function testTheWindowNeverExceedsMaxConcurrent(): void
    {
        $results = (new CurlMultiPool(maxConcurrent: 2))->execute($this->factories(6, delayMs: 200));

        self::assertCount(6, $results);
        foreach ($results as $result) {
            self::assertSame(200, $result['httpCode']);
        }
        self::assertSame(2, self::$server->maxConcurrency(), 'six requests through a window of two');
    }

    public function testAConnectionErrorIsReportedWithoutStoppingTheOthers(): void
    {
        $results = (new CurlMultiPool())->execute([
            'ok' => fn (): \CurlHandle => $this->handle('fine'),
            'dead' => fn (): \CurlHandle => $this->handle('fine', $this->deadPort()),
        ]);

        self::assertNull($results['ok']['error']);
        self::assertSame(200, $results['ok']['httpCode']);
        self::assertNotNull($results['dead']['error']);
        self::assertNull($results['dead']['response']);
        self::assertSame(0, $results['dead']['httpCode']);
    }

    public function testAFactoryThatThrowsPropagatesTheException(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('cannot build the request');

        (new CurlMultiPool())->execute([
            'bad' => static function (): \CurlHandle {
                throw new \RuntimeException('cannot build the request');
            },
        ]);
    }

    /**
     * Builds N factories that each call the slow method of the fake server.
     *
     * @return array<string, callable(): \CurlHandle>
     */
    private function factories(int $count, int $delayMs): array
    {
        $factories = [];
        for ($i = 1; $i <= $count; $i++) {
            self::$server->enqueueOk('slow', $i, delayMs: $delayMs);
            $factories['req' . $i] = fn (): \CurlHandle => $this->handle('slow');
        }

        return $factories;
    }

    private function handle(string $method, ?int $port = null): \CurlHandle
    {
        $handle = curl_init();
        curl_setopt_array($handle, [
            CURLOPT_URL => 'http://127.0.0.1:' . ($port ?? self::$server->port) . '/botT/' . $method,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => ['x' => '1'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 5,
        ]);

        return $handle;
    }

    private function deadPort(): int
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr((string) stream_socket_get_name($probe, false), strlen('127.0.0.1:'));
        fclose($probe);

        return $port;
    }
}
