<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Unit;

use Bazzastyle\BazzaBot\Bot;
use Bazzastyle\BazzaBot\Exception\ConfigException;
use Bazzastyle\BazzaBot\Http\TelegramClient;
use Bazzastyle\BazzaBot\Log\TelegramLogHandler;
use Bazzastyle\BazzaBot\RateLimit\{FileRateLimiter, RateLimiterInterface, TelegramRateLimiter};
use Bazzastyle\BazzaBot\Routing\Context;
use PHPUnit\Framework\TestCase;

final class BotTest extends TestCase
{
    /** @var array<int, string> */
    private array $workDirs = [];

    public function testMissingTokenWithoutOverrideThrows(): void
    {
        $envPath = $this->writeEnv(['TELEGRAM_BOT_TOKEN' => '']);

        $this->expectException(ConfigException::class);
        Bot::fromEnvFile($envPath);
    }

    public function testTokenOverrideIsUsedWhenEnvTokenIsEmpty(): void
    {
        // Several bots sharing one .env (shared secret/DB/rate limits) with
        // TELEGRAM_BOT_TOKEN left blank: the per-request token (e.g. from
        // "?api=" on the webhook URL) must be accepted without requiring
        // TELEGRAM_BOT_TOKEN to be set.
        $envPath = $this->writeEnv(['TELEGRAM_BOT_TOKEN' => '']);

        $bot = Bot::fromEnvFile($envPath, 'override-token-123');

        self::assertSame('override-token-123', $this->extractToken($bot->client));
    }

    public function testTokenOverrideTakesPrecedenceOverEnvToken(): void
    {
        $envPath = $this->writeEnv(['TELEGRAM_BOT_TOKEN' => 'env-token-456']);

        $bot = Bot::fromEnvFile($envPath, 'override-token-123');

        self::assertSame('override-token-123', $this->extractToken($bot->client));
    }

    public function testFallsBackToEnvTokenWhenOverrideIsNullOrEmpty(): void
    {
        $envPath = $this->writeEnv(['TELEGRAM_BOT_TOKEN' => 'env-token-456']);

        self::assertSame('env-token-456', $this->extractToken(Bot::fromEnvFile($envPath)->client));
        self::assertSame('env-token-456', $this->extractToken(Bot::fromEnvFile($envPath, null)->client));
        self::assertSame('env-token-456', $this->extractToken(Bot::fromEnvFile($envPath, '')->client));
    }

    public function testTheTelegramLogHandlerIsWiredOnlyWhenALogChatIsConfigured(): void
    {
        self::assertCount(1, $this->loggersOf(Bot::fromEnvFile($this->writeEnv([]))), 'file logger only');

        $loggers = $this->loggersOf(Bot::fromEnvFile($this->writeEnv([
            'TELEGRAM_LOG_CHAT_ID' => '123456',
            'TELEGRAM_LOG_LEVEL' => 'error',
        ])));

        self::assertCount(2, $loggers);
        self::assertInstanceOf(TelegramLogHandler::class, $loggers[1]);
        self::assertSame(123456, $this->privateOf($loggers[1], 'chatId'), 'a numeric chat id becomes an int');
        self::assertSame('error', $this->privateOf($loggers[1], 'minLevel'));
    }

    public function testALogChatThatIsAUsernameStaysAString(): void
    {
        $loggers = $this->loggersOf(Bot::fromEnvFile($this->writeEnv(['TELEGRAM_LOG_CHAT_ID' => '@alerts'])));

        self::assertSame('@alerts', $this->privateOf($loggers[1], 'chatId'));
    }

    public function testAdminsAreParsedFromEnv(): void
    {
        $envPath = $this->writeEnv(['ADMINS' => '111111111,222222222']);

        $bot = Bot::fromEnvFile($envPath);

        self::assertTrue($bot->admins->isAdmin(111111111));
        self::assertTrue($bot->admins->isAdmin(222222222));
        self::assertFalse($bot->admins->isAdmin(333333333));
    }

    public function testAdminsIsEmptyWhenNotConfigured(): void
    {
        $envPath = $this->writeEnv([]);

        $bot = Bot::fromEnvFile($envPath);

        self::assertTrue($bot->admins->isEmpty());
    }

    public function testRateLimiterIsInMemoryByDefault(): void
    {
        $dir = $this->workDir();
        $bot = Bot::fromEnvFile($this->writeEnv(['APP_LOG_PATH' => $dir . '/bot.log']));

        self::assertInstanceOf(TelegramRateLimiter::class, $this->extractRateLimiter($bot->client));
        self::assertSame([], glob($dir . '/rate_limit_*'));
    }

    public function testFileRateLimiterIsSelectedByConfiguration(): void
    {
        $dir = $this->workDir();
        $bot = Bot::fromEnvFile($this->writeEnv([
            'APP_LOG_PATH' => $dir . '/bot.log',
            'RATE_LIMIT_STORAGE' => 'file',
            'RATE_LIMIT_STORAGE_PATH' => $dir . '/custom/limits.json',
        ]));

        self::assertInstanceOf(FileRateLimiter::class, $this->extractRateLimiter($bot->client));
        self::assertDirectoryExists($dir . '/custom');
    }

    public function testFileRateLimiterStateIsKeptPerBotToken(): void
    {
        $dir = $this->workDir();
        $env = $this->writeEnv(['APP_LOG_PATH' => $dir . '/bot.log', 'RATE_LIMIT_STORAGE' => 'file', 'TELEGRAM_BOT_TOKEN' => '']);

        foreach (['token-a', 'token-b'] as $token) {
            // Touch the limiter directly: a test must never reach the real Telegram API.
            $this->extractRateLimiter(Bot::fromEnvFile($env, $token)->client)->acquire(null, false);
        }

        $files = glob($dir . '/rate_limit_*.json') ?: [];
        self::assertCount(2, $files, 'two bots sharing one .env must not share their limits');
        foreach ($files as $file) {
            self::assertStringNotContainsString('token-', $file, 'the token itself must never appear in a path');
        }
    }

    public function testUnknownRateLimitStorageThrows(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('RATE_LIMIT_STORAGE');

        Bot::fromEnvFile($this->writeEnv(['RATE_LIMIT_STORAGE' => 'redis']));
    }

    public function testWebhookFailuresAreBoundedByWebhookMaxRetries(): void
    {
        $dir = $this->workDir();
        $bot = Bot::fromEnvFile($this->writeEnv(['APP_LOG_PATH' => $dir . '/bot.log', 'WEBHOOK_MAX_RETRIES' => '1']));
        $bot->router->command('boom', static function (Context $c): void {
            throw new \RuntimeException('boom');
        });

        self::assertSame(500, $bot->handleWebhook($this->updateBody(11)));
        self::assertSame(200, $bot->handleWebhook($this->updateBody(11)), 'retry budget spent');
        self::assertNotEmpty(glob($dir . '/webhook_failures_*/*.failures'));
    }

    public function testWebhookRetriesDefaultToThree(): void
    {
        $bot = Bot::fromEnvFile($this->writeEnv(['APP_LOG_PATH' => $this->workDir() . '/bot.log']));
        $bot->router->command('boom', static function (Context $c): void {
            throw new \RuntimeException('boom');
        });

        $statuses = array_map(fn (): int => $bot->handleWebhook($this->updateBody(12)), range(1, 5));

        self::assertSame([500, 500, 500, 200, 200], $statuses);
    }

    public function testZeroWebhookMaxRetriesAcknowledgesTheFirstFailure(): void
    {
        $dir = $this->workDir();
        $bot = Bot::fromEnvFile($this->writeEnv(['APP_LOG_PATH' => $dir . '/bot.log', 'WEBHOOK_MAX_RETRIES' => '0']));
        $bot->router->command('boom', static function (Context $c): void {
            throw new \RuntimeException('boom');
        });

        self::assertSame(200, $bot->handleWebhook($this->updateBody(14)), 'zero is "never ask for a retry", not "disabled"');
    }

    public function testNegativeWebhookMaxRetriesKeepsTheLegacyBehaviour(): void
    {
        $dir = $this->workDir();
        $bot = Bot::fromEnvFile($this->writeEnv(['APP_LOG_PATH' => $dir . '/bot.log', 'WEBHOOK_MAX_RETRIES' => '-1']));
        $bot->router->command('boom', static function (Context $c): void {
            throw new \RuntimeException('boom');
        });

        self::assertSame(500, $bot->handleWebhook($this->updateBody(13)));
        self::assertSame(500, $bot->handleWebhook($this->updateBody(13)));
        self::assertSame([], glob($dir . '/webhook_failures_*'));
    }

    public function testWebhookIgnoresAnUpdateItAlreadyProcessed(): void
    {
        $dir = $this->workDir();
        $bot = Bot::fromEnvFile($this->writeEnv(['APP_LOG_PATH' => $dir . '/bot.log']));
        $runs = 0;
        $bot->router->command('boom', function (Context $c) use (&$runs): void {
            $runs++;
        });

        self::assertSame(200, $bot->handleWebhook($this->updateBody(21)));
        self::assertSame(200, $bot->handleWebhook($this->updateBody(21)));

        self::assertSame(1, $runs);
        self::assertNotEmpty(glob($dir . '/webhook_updates_*/21.update'));
    }

    public function testWebhookDeduplicationCanBeDisabled(): void
    {
        $dir = $this->workDir();
        $bot = Bot::fromEnvFile($this->writeEnv(['APP_LOG_PATH' => $dir . '/bot.log', 'WEBHOOK_DEDUP_TTL' => '0']));
        $runs = 0;
        $bot->router->command('boom', function (Context $c) use (&$runs): void {
            $runs++;
        });

        $bot->handleWebhook($this->updateBody(22));
        $bot->handleWebhook($this->updateBody(22));

        self::assertSame(2, $runs);
        self::assertSame([], glob($dir . '/webhook_updates_*'));
    }

    public function testLogsRotateDailyForSevenDaysByDefault(): void
    {
        $dir = $this->workDir();
        touch($dir . '/bot-2000-01-01.log'); // before the Bot exists: building it already logs a warning
        $bot = Bot::fromEnvFile($this->writeEnv(['APP_LOG_PATH' => $dir . '/bot.log', 'APP_DEBUG' => 'true']));

        $bot->logger->info('hello');

        self::assertFileExists($dir . '/bot-' . date('Y-m-d') . '.log');
        self::assertFileDoesNotExist($dir . '/bot.log');
        self::assertFileDoesNotExist($dir . '/bot-2000-01-01.log', 'older than the default 7 days');
    }

    public function testLogRetentionComesFromTheEnvFile(): void
    {
        $dir = $this->workDir();
        $yesterday = date('Y-m-d', strtotime('-1 day'));
        $old = date('Y-m-d', strtotime('-3 days'));
        touch($dir . "/bot-{$yesterday}.log");
        touch($dir . "/bot-{$old}.log");
        $bot = Bot::fromEnvFile($this->writeEnv(['APP_LOG_PATH' => $dir . '/bot.log', 'LOG_RETENTION_DAYS' => '3']));

        $bot->logger->warning('x');

        self::assertFileExists($dir . "/bot-{$yesterday}.log");
        self::assertFileDoesNotExist($dir . "/bot-{$old}.log", 'outside a 3-day window');
    }

    public function testZeroRetentionKeepsTheSingleLogFile(): void
    {
        $dir = $this->workDir();
        $bot = Bot::fromEnvFile($this->writeEnv(['APP_LOG_PATH' => $dir . '/bot.log', 'LOG_RETENTION_DAYS' => '0']));

        $bot->logger->warning('x');

        self::assertFileExists($dir . '/bot.log');
    }

    private function updateBody(int $updateId): string
    {
        return json_encode([
            'update_id' => $updateId,
            'message' => ['message_id' => 1, 'date' => 1, 'chat' => ['id' => 1, 'type' => 'private'], 'text' => '/boom'],
        ], JSON_THROW_ON_ERROR);
    }

    /** Creates a throw-away directory that is removed when the test ends. */
    private function workDir(): string
    {
        $dir = sys_get_temp_dir() . '/tgfw_botwork_' . uniqid('', true);
        mkdir($dir, 0775, true);
        $this->workDirs[] = $dir;

        return $dir;
    }

    protected function tearDown(): void
    {
        foreach ($this->workDirs as $dir) {
            $items = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($items as $item) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            rmdir($dir);
        }
        $this->workDirs = [];
    }

    private function extractRateLimiter(TelegramClient $client): RateLimiterInterface
    {
        return (new \ReflectionProperty(TelegramClient::class, 'rateLimiter'))->getValue($client);
    }

    /** @param array<string, string> $overrides */
    private function writeEnv(array $overrides): string
    {
        $defaults = [
            'TELEGRAM_BOT_TOKEN' => 'default-token',
            'APP_LOG_PATH' => sys_get_temp_dir() . '/tgfw_bot_test_' . uniqid('', true) . '.log',
        ];

        $values = array_merge($defaults, $overrides);

        $lines = [];
        foreach ($values as $key => $value) {
            $lines[] = "{$key}={$value}";
        }

        $path = tempnam(sys_get_temp_dir(), 'tgfw_bot_test_env_');
        file_put_contents($path, implode("\n", $lines) . "\n");

        return $path;
    }

    private function extractToken(TelegramClient $client): string
    {
        $property = new \ReflectionProperty(TelegramClient::class, 'token');

        return $property->getValue($client);
    }

    /** @return array<int, object> */
    private function loggersOf(Bot $bot): array
    {
        $loggers = $this->privateOf($bot->logger, 'loggers');
        self::assertIsArray($loggers);

        return array_values($loggers);
    }

    private function privateOf(object $object, string $property): mixed
    {
        return (new \ReflectionProperty($object, $property))->getValue($object);
    }
}
