<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Unit\Http;

use Bazzastyle\BazzaBot\Http\TelegramClient;
use Bazzastyle\BazzaBot\Tests\Support\{RecordingLogger, RecordingRateLimiter, ScriptedTransport};
use PHPUnit\Framework\TestCase;

/**
 * callMany()/broadcast() send again only the requests that failed, for network errors, 5xx and 429.
 */
final class TelegramClientBulkRetryTest extends TestCase
{
    private ScriptedTransport $transport;
    private RecordingRateLimiter $limiter;
    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->transport = new ScriptedTransport();
        $this->limiter = new RecordingRateLimiter();
        $this->logger = new RecordingLogger();
    }

    public function testANetworkErrorIsRetriedAndOnlyThatRequest(): void
    {
        $this->transport->networkError('flaky')->ok('flaky', 'second-time')->ok('good', 'fine');

        $responses = $this->client()->callMany([
            'a' => ['method' => 'flaky'],
            'b' => ['method' => 'good'],
        ]);

        self::assertSame('second-time', $responses['a']->result);
        self::assertSame('fine', $responses['b']->result);
        self::assertSame(2, $this->transport->attempts['flaky']);
        self::assertSame(1, $this->transport->attempts['good'], 'a success is never sent again');
        self::assertContains('Telegram request failed (bulk), retrying', $this->logger->messages('warning'));
    }

    public function testANetworkErrorStillFailingAfterTheBudgetIsReturnedAsAFailure(): void
    {
        $this->transport->networkError('down');

        $responses = $this->client(maxRetries: 2)->callMany(['x' => ['method' => 'down']]);

        self::assertFalse($responses['x']->ok);
        self::assertSame('Connection reset by peer', $responses['x']->description);
        self::assertSame(3, $this->transport->attempts['down'], 'one attempt plus two retries');
    }

    public function testARateLimitedRequestForAChatIsRetriedAfterTellingTheLimiter(): void
    {
        $this->transport->rateLimited('sendMessage', 0)->ok('sendMessage', 'sent');

        $responses = $this->client()->callMany(['m' => ['method' => 'sendMessage', 'params' => ['chat_id' => 42, 'text' => 'x']]]);

        self::assertTrue($responses['m']->ok);
        self::assertSame(2, $this->transport->attempts['sendMessage']);
        self::assertSame(
            [429, null],
            array_column($this->limiter->responses, 'errorCode'),
            'the limiter hears about the 429 before the retry, so it can hold the chat back',
        );
        self::assertSame([42, 42], array_column($this->limiter->acquired, 'chatId'), 'the retry is paced again');
    }

    public function testARateLimitedRequestWithoutAChatWaitsForRetryAfterItself(): void
    {
        $this->transport->rateLimited('getMe', 1)->ok('getMe', 'me');

        $start = microtime(true);
        $responses = $this->client()->callMany(['m' => ['method' => 'getMe']]);

        self::assertTrue($responses['m']->ok);
        self::assertGreaterThan(0.9, microtime(true) - $start);
    }

    public function testARateLimitPersistingAfterTheBudgetIsReturnedNotThrown(): void
    {
        $this->transport->rateLimited('sendMessage', 0);

        $responses = $this->client(maxRetries: 1)->callMany(['m' => ['method' => 'sendMessage', 'params' => ['chat_id' => 42, 'text' => 'x']]]);

        self::assertFalse($responses['m']->ok);
        self::assertSame(429, $responses['m']->errorCode);
        self::assertSame(2, $this->transport->attempts['sendMessage']);
    }

    public function testADefinitiveApiErrorIsNeverRetried(): void
    {
        $this->transport->on('bad', (string) json_encode(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request']), 400);

        $responses = $this->client()->callMany(['x' => ['method' => 'bad']]);

        self::assertSame(400, $responses['x']->errorCode);
        self::assertSame(1, $this->transport->attempts['bad']);
    }

    public function testAllThreeKindsOfFailureAreRetriedInTheSameRound(): void
    {
        $this->transport
            ->networkError('net')->ok('net', 'n')
            ->on('srv', '{"ok":false,"error_code":500,"description":"Internal"}', 500)->ok('srv', 's')
            ->rateLimited('rate', 0)->ok('rate', 'r')
            ->ok('fine', 'f');

        $responses = $this->client()->callMany([
            'n' => ['method' => 'net'],
            's' => ['method' => 'srv'],
            'r' => ['method' => 'rate', 'params' => ['chat_id' => 7]],
            'f' => ['method' => 'fine'],
        ]);

        self::assertSame(['n' => 'n', 's' => 's', 'r' => 'r', 'f' => 'f'], array_map(static fn ($r): mixed => $r->result, $responses));
        self::assertSame([2, 2, 2, 1], [$this->transport->attempts['net'], $this->transport->attempts['srv'], $this->transport->attempts['rate'], $this->transport->attempts['fine']]);
    }

    public function testBroadcastBenefitsFromTheSameRetries(): void
    {
        $this->transport->networkError('sendMessage')->ok('sendMessage', 'sent');

        $results = iterator_to_array($this->client()->broadcast('sendMessage', [11], ['text' => 'news']));

        self::assertTrue($results[11]->ok);
        self::assertSame(2, $this->transport->attempts['sendMessage']);
    }

    private function client(int $maxRetries = 2): TelegramClient
    {
        return new TelegramClient(
            'TOKEN',
            $this->limiter,
            $this->logger,
            'https://example.invalid/bot',
            maxRetries: $maxRetries,
            transport: $this->transport,
        );
    }
}
