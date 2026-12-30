<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Unit\Testing;

use Bazzastyle\BazzaBot\Testing\FakeTransport;
use PHPUnit\Framework\TestCase;

/** The recording transport behind FakeTelegram: what it answers and what it remembers. */
final class FakeTransportTest extends TestCase
{
    public function testWithNothingQueuedEveryCallSucceedsWithTrue(): void
    {
        $transport = new FakeTransport();

        self::assertSame(['{"ok":true,"result":true}', 200, null], $this->call($transport, 'getMe'));
    }

    public function testAQueuedAnswerDefaultsToHttp200AndIsServedOnce(): void
    {
        $transport = new FakeTransport();
        $transport->queue('getMe', '{"ok":true,"result":1}');

        self::assertSame(['{"ok":true,"result":1}', 200, null], $this->call($transport, 'getMe'));
        self::assertSame(['{"ok":true,"result":true}', 200, null], $this->call($transport, 'getMe'), 'then the default again');
    }

    public function testAQueuedTransportErrorHasNoBodyAndNoHttpStatus(): void
    {
        $transport = new FakeTransport();
        $transport->queue('getMe', 'ignored', 200, 'Could not resolve host');

        self::assertSame(['', 0, 'Could not resolve host'], $this->call($transport, 'getMe'));
    }

    public function testQueuesAreKeptPerMethod(): void
    {
        $transport = new FakeTransport();
        $transport->queue('getMe', '{"ok":true,"result":"me"}');

        self::assertSame('{"ok":true,"result":true}', $this->call($transport, 'sendMessage')[0]);
        self::assertSame('{"ok":true,"result":"me"}', $this->call($transport, 'getMe')[0]);
    }

    public function testRequestsOfOneMethodAreListedFromZeroInOrder(): void
    {
        $transport = new FakeTransport();
        $this->call($transport, 'getMe');
        $this->call($transport, 'sendMessage', ['text' => 'a']);
        $this->call($transport, 'sendMessage', ['text' => 'b']);

        $sent = $transport->requests('sendMessage');

        self::assertSame([0, 1], array_keys($sent));
        self::assertSame(['a', 'b'], array_map(static fn (array $r): mixed => $r['params']['text'], $sent));
        self::assertCount(3, $transport->requests());
    }

    public function testBulkCallsAreAnsweredInOrderUnderTheirOwnKeys(): void
    {
        $transport = new FakeTransport();
        $transport->queue('sendMessage', '', 0, 'timeout');

        $results = $transport->sendMany([
            7 => static fn (): array => ['url' => 'u', 'method' => 'sendMessage', 'params' => [], 'fields' => [], 'timeout' => 1],
            8 => static fn (): array => ['url' => 'u', 'method' => 'sendMessage', 'params' => [], 'fields' => [], 'timeout' => 1],
        ], 1);

        self::assertSame(['7', '8'], array_map('strval', array_keys($results)));
        self::assertSame(['response' => null, 'error' => 'timeout', 'httpCode' => 0], $results['7']);
        self::assertSame(['response' => '{"ok":true,"result":true}', 'error' => null, 'httpCode' => 200], $results['8']);
    }

    /**
     * @param array<string, mixed> $params
     * @return array{0: string, 1: int, 2: string|null}
     */
    private function call(FakeTransport $transport, string $method, array $params = []): array
    {
        return $transport->send('https://fake.invalid/bot', $method, $params, [], 5, 5);
    }
}
