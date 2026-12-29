<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Unit\Http;

use Bazzastyle\BazzaBot\Http\{TelegramClient, TelegramResponse};
use Bazzastyle\BazzaBot\Tests\Support\{FakeTelegramServer, RecordingLogger, RecordingRateLimiter};
use PHPUnit\Framework\TestCase;

/**
 * Retry of server-side (5xx) errors, chat migration and unreachable recipients,
 * against the local fake Telegram server.
 */
final class TelegramClientErrorHandlingTest extends TestCase
{
    private static FakeTelegramServer $server;

    private RecordingLogger $logger;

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
        $this->logger = new RecordingLogger();
    }

    public function testServerErrorIsRetriedAndThenSucceeds(): void
    {
        self::$server->enqueueError('sendMessage', 500, 'Internal Server Error');
        self::$server->enqueueOk('sendMessage', ['message_id' => 7]);

        $response = $this->client()->call('sendMessage', ['chat_id' => 1, 'text' => 'x']);

        self::assertTrue($response->ok);
        self::assertCount(2, self::$server->requests('sendMessage'));
        self::assertNotEmpty($this->logger->messages('warning'));
    }

    public function testServerErrorWithAnHtmlBodyIsRetriedToo(): void
    {
        self::$server->enqueue('getMe', '<html>502 Bad Gateway</html>', 502);
        self::$server->enqueueOk('getMe', ['id' => 1]);

        self::assertTrue($this->client()->call('getMe')->ok);
        self::assertCount(2, self::$server->requests('getMe'));
    }

    public function testServerErrorIsReturnedWhenTheRetryBudgetIsExhausted(): void
    {
        for ($i = 0; $i < 5; $i++) {
            self::$server->enqueueError('sendMessage', 503, 'Service Unavailable');
        }

        $response = $this->client(maxRetries: 1)->call('sendMessage', ['chat_id' => 1, 'text' => 'x']);

        self::assertFalse($response->ok);
        self::assertSame(503, $response->errorCode);
        self::assertCount(2, self::$server->requests('sendMessage'), 'one attempt plus one retry');
    }

    public function testServerErrorsAreNotRetriedWhenDisabled(): void
    {
        self::$server->enqueueError('sendMessage', 500, 'Internal Server Error');
        self::$server->enqueueOk('sendMessage');

        $response = $this->client(retryServerErrors: false)->call('sendMessage', ['chat_id' => 1, 'text' => 'x']);

        self::assertFalse($response->ok);
        self::assertCount(1, self::$server->requests('sendMessage'));
    }

    public function testClientErrorsAreNeverRetried(): void
    {
        self::$server->enqueueError('sendMessage', 400, 'Bad Request: message text is empty');
        self::$server->enqueueOk('sendMessage');

        $response = $this->client()->call('sendMessage', ['chat_id' => 1, 'text' => '']);

        self::assertSame(400, $response->errorCode);
        self::assertCount(1, self::$server->requests('sendMessage'));
    }

    public function testMigrationIsFollowedAndTheListenerIsTold(): void
    {
        self::$server->enqueueError(
            'sendMessage',
            400,
            'Bad Request: group chat was upgraded to a supergroup chat',
            ['migrate_to_chat_id' => -1001234567890],
        );
        self::$server->enqueueOk('sendMessage', ['message_id' => 9]);

        $seen = [];
        $client = $this->client();
        $client->onChatMigrated(function (int|string $old, int $new) use (&$seen): void {
            $seen[] = [$old, $new];
        });

        $response = $client->call('sendMessage', ['chat_id' => -555, 'text' => 'hi']);

        self::assertTrue($response->ok);
        self::assertSame([[-555, -1001234567890]], $seen);
        $requests = self::$server->requests('sendMessage');
        self::assertCount(2, $requests);
        self::assertSame('-555', $requests[0]['post']['chat_id']);
        self::assertSame('-1001234567890', $requests[1]['post']['chat_id']);
        self::assertSame('hi', $requests[1]['post']['text'], 'the other parameters are preserved');
    }

    public function testMigrationIsLeftAloneWithoutAListener(): void
    {
        self::$server->enqueueError('sendMessage', 400, 'Bad Request: group chat was upgraded', ['migrate_to_chat_id' => -1009]);

        $response = $this->client()->call('sendMessage', ['chat_id' => -5, 'text' => 'x']);

        self::assertFalse($response->ok);
        self::assertSame(-1009, $response->getMigrateToChatId());
        self::assertCount(1, self::$server->requests('sendMessage'));
    }

    public function testMigrationIsFollowedAtMostOncePerCall(): void
    {
        self::$server->enqueueError('sendMessage', 400, 'upgraded', ['migrate_to_chat_id' => -1009]);
        self::$server->enqueueError('sendMessage', 400, 'upgraded', ['migrate_to_chat_id' => -1010]);
        self::$server->enqueueOk('sendMessage');

        $client = $this->client();
        $client->onChatMigrated(static function (): void {
        });
        $client->call('sendMessage', ['chat_id' => -5, 'text' => 'x']);

        self::assertLessThanOrEqual(3, count(self::$server->requests('sendMessage')), 'no unbounded loop');
    }

    public function testBlockedUserNotifiesTheListener(): void
    {
        self::$server->enqueueError('sendMessage', 403, 'Forbidden: bot was blocked by the user');

        $seen = [];
        $client = $this->client();
        $client->onRecipientUnreachable(function (int|string $chatId, TelegramResponse $r) use (&$seen): void {
            $seen[] = [$chatId, $r->errorCode];
        });

        $response = $client->call('sendMessage', ['chat_id' => 42, 'text' => 'x']);

        self::assertFalse($response->ok, 'the failed response is still returned');
        self::assertSame([[42, 403]], $seen);
        self::assertCount(1, self::$server->requests('sendMessage'), 'a blocked user is not retried');
    }

    public function testTemporaryErrorsDoNotNotifyTheUnreachableListener(): void
    {
        self::$server->enqueueError('sendMessage', 400, 'Bad Request: message is too long');

        $calls = 0;
        $client = $this->client();
        $client->onRecipientUnreachable(function () use (&$calls): void {
            $calls++;
        });
        $client->call('sendMessage', ['chat_id' => 42, 'text' => 'x']);

        self::assertSame(0, $calls);
    }

    public function testAThrowingListenerDoesNotBreakTheCall(): void
    {
        self::$server->enqueueError('sendMessage', 403, 'Forbidden: bot was blocked by the user');

        $client = $this->client();
        $client->onRecipientUnreachable(static function (): void {
            throw new \RuntimeException('db down');
        });

        $response = $client->call('sendMessage', ['chat_id' => 42, 'text' => 'x']);

        self::assertSame(403, $response->errorCode);
        self::assertNotEmpty($this->logger->messages('error'));
    }

    public function testBroadcastNotifiesAboutUnreachableAndMigratedChats(): void
    {
        self::$server->enqueueOk('sendMessage');
        self::$server->enqueueError('sendMessage', 403, 'Forbidden: bot was blocked by the user');
        self::$server->enqueueError('sendMessage', 400, 'upgraded', ['migrate_to_chat_id' => -1001]);

        $unreachable = [];
        $migrated = [];
        $client = $this->client();
        $client->onRecipientUnreachable(function (int|string $id) use (&$unreachable): void {
            $unreachable[] = (string) $id;
        });
        $client->onChatMigrated(function (int|string $old, int $new) use (&$migrated): void {
            $migrated[(string) $old] = $new;
        });

        $results = iterator_to_array($client->broadcast('sendMessage', [1, 2, 3], ['text' => 'x']));

        self::assertCount(3, $results);
        self::assertCount(1, $unreachable);
        self::assertCount(1, $migrated);
        self::assertCount(3, self::$server->requests('sendMessage'), 'broadcast notifies but never resends');
    }

    private function client(int $maxRetries = 2, bool $retryServerErrors = true): TelegramClient
    {
        return new TelegramClient(
            '123456:SECRET-TOKEN-VALUE',
            new RecordingRateLimiter(),
            $this->logger,
            self::$server->baseUrl,
            5,
            2,
            $maxRetries,
            retryServerErrors: $retryServerErrors,
        );
    }
}
