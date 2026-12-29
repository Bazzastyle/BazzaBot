<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Unit\Log;

use Bazzastyle\BazzaBot\Http\TelegramClient;
use Bazzastyle\BazzaBot\Log\TelegramLogHandler;
use Bazzastyle\BazzaBot\RateLimit\TelegramRateLimiter;
use Bazzastyle\BazzaBot\Tests\Support\FakeTelegramServer;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;

/**
 * The handler talks to the real client, so these tests check what Telegram would actually receive.
 * They exist because a positional sendMessage() call here silently stopped working when the Bot API
 * changed the order of sendMessage's parameters, and the handler swallows every error by design.
 */
final class TelegramLogHandlerTest extends TestCase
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

    public function testACriticalEntryIsSentToTheConfiguredChatAsHtml(): void
    {
        $this->handler(chatId: -1001234)->critical('Database <down> & "unreachable"', ['host' => 'db1']);

        $requests = self::$server->requests('sendMessage');
        self::assertCount(1, $requests);

        $post = $requests[0]['post'];
        self::assertSame('-1001234', $post['chat_id'], 'the chat id must be sent as chat_id, not as the text');
        self::assertSame('HTML', $post['parse_mode']);
        self::assertArrayNotHasKey('business_connection_id', $post);
        self::assertStringContainsString('<b>CRITICAL</b>', $post['text']);
        self::assertStringContainsString('Database &lt;down&gt; &amp; &quot;unreachable&quot;', $post['text'], 'the message is HTML-escaped');
        self::assertStringContainsString('db1', $post['text'], 'the context is included');
    }

    public function testAUsernameChatIdIsAlsoSentAsChatId(): void
    {
        $this->handler(chatId: '@ops_channel')->critical('boom');

        self::assertSame('@ops_channel', self::$server->requests('sendMessage')[0]['post']['chat_id']);
    }

    public function testEntriesBelowTheMinimumLevelAreNotSent(): void
    {
        $handler = $this->handler(chatId: 1, minLevel: LogLevel::ERROR);

        $handler->warning('not important');
        $handler->info('noise');

        self::assertSame([], self::$server->requests('sendMessage'));

        $handler->error('important');
        self::assertCount(1, self::$server->requests('sendMessage'));
    }

    public function testAFailureToSendNeverBreaksTheCaller(): void
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr((string) stream_socket_get_name($probe, false), strlen('127.0.0.1:'));
        fclose($probe);

        $client = new TelegramClient('tok', new TelegramRateLimiter(), null, 'http://127.0.0.1:' . $port . '/bot', 1, 1, 0);
        $handler = new TelegramLogHandler($client, 1, LogLevel::CRITICAL);

        $handler->critical('nobody is listening');

        $this->addToAssertionCount(1); // reaching this line without an exception is the assertion
    }

    private function handler(int|string $chatId, string $minLevel = LogLevel::CRITICAL): TelegramLogHandler
    {
        $client = new TelegramClient('tok', new TelegramRateLimiter(), null, self::$server->baseUrl, 5, 2, 0);

        return new TelegramLogHandler($client, $chatId, $minLevel);
    }
}
