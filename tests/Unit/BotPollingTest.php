<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Unit;

use Bazzastyle\BazzaBot\Bot;
use Bazzastyle\BazzaBot\Routing\Context;
use Bazzastyle\BazzaBot\Tests\Support\FakeTelegramServer;
use Bazzastyle\BazzaBot\Update\UpdateType;
use PHPUnit\Framework\TestCase;

/**
 * Bot::runPolling() end to end: the bot assembled from a .env, the real polling loop and the fake Telegram server.
 * The loop is ended the way an operator ends it, with SIGTERM, which also exercises the signal handlers.
 */
final class BotPollingTest extends TestCase
{
    private static FakeTelegramServer $server;

    private string $workDir;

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
        if (!function_exists('pcntl_signal') || !function_exists('posix_kill')) {
            self::markTestSkipped('needs pcntl and posix to stop the loop with SIGTERM');
        }
        self::$server->waitIdle();
        self::$server->reset();
        $this->workDir = sys_get_temp_dir() . '/tgfw_botpoll_' . uniqid('', true);
        mkdir($this->workDir, 0775, true);
    }

    protected function tearDown(): void
    {
        if (function_exists('pcntl_signal')) {
            pcntl_signal(SIGTERM, SIG_DFL);
            pcntl_signal(SIGINT, SIG_DFL);
        }
        foreach (glob($this->workDir . '/{,.}*', GLOB_BRACE) ?: [] as $file) {
            is_file($file) && unlink($file);
        }
        @rmdir($this->workDir);
    }

    public function testRunPollingDispatchesToTheBotRouterAndStopsOnSigterm(): void
    {
        $bot = $this->bot();
        self::$server->enqueueOk('getUpdates', [$this->update(30, 'ciao')]);

        $seen = [];
        $bot->router->onUpdateType(UpdateType::Message, static function (Context $c) use (&$seen): void {
            $seen[] = $c->update->getText();
            posix_kill(posix_getpid(), SIGTERM);
        });

        $offsetFile = $this->workDir . '/custom.offset';
        $bot->runPolling($offsetFile);

        self::assertSame(['ciao'], $seen);
        self::assertSame('31', file_get_contents($offsetFile));
    }

    public function testTheOffsetFileDefaultsToNextToTheLogFile(): void
    {
        $bot = $this->bot();
        self::$server->enqueueOk('getUpdates', [$this->update(40, 'x')]);
        $bot->router->onUpdateType(UpdateType::Message, static function (Context $c): void {
            posix_kill(posix_getpid(), SIGINT);
        });

        $bot->runPolling();

        self::assertSame('41', file_get_contents($this->workDir . '/polling.offset'));
    }

    private function bot(): Bot
    {
        $env = $this->workDir . '/.env';
        file_put_contents($env, implode("\n", [
            'TELEGRAM_BOT_TOKEN=polling-token',
            'APP_LOG_PATH=' . $this->workDir . '/bot.log',
            'TELEGRAM_API_ENDPOINT=' . self::$server->baseUrl,
        ]) . "\n");

        return Bot::fromEnvFile($env);
    }

    /** @return array<string, mixed> */
    private function update(int $id, string $text): array
    {
        return [
            'update_id' => $id,
            'message' => ['message_id' => 1, 'date' => 0, 'chat' => ['id' => 1, 'type' => 'private'], 'text' => $text],
        ];
    }
}
