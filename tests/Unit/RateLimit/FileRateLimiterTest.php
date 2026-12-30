<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Unit\RateLimit;

use Bazzastyle\BazzaBot\Exception\ConfigException;
use Bazzastyle\BazzaBot\Http\TelegramResponse;
use Bazzastyle\BazzaBot\RateLimit\FileRateLimiter;
use Bazzastyle\BazzaBot\Tests\Support\PhpBinary;
use PHPUnit\Framework\TestCase;

final class FileRateLimiterTest extends TestCase
{
    private string $stateFile;

    protected function setUp(): void
    {
        $this->stateFile = sys_get_temp_dir() . '/tgfw_rl_' . uniqid('', true) . '.json';
    }

    protected function tearDown(): void
    {
        @unlink($this->stateFile);
    }

    public function testPerChatLimitBlocksTheRequestAfterTheBucketIsEmpty(): void
    {
        $limiter = new FileRateLimiter($this->stateFile, globalPerSecond: 100, chatPerSecond: 2);

        self::assertSame(0.0, $limiter->reserve(1, false));
        self::assertSame(0.0, $limiter->reserve(1, false));

        $wait = $limiter->reserve(1, false);
        self::assertGreaterThan(0.0, $wait);
        self::assertLessThanOrEqual(0.5, $wait, 'one token every 0.5 s at 2 per second');
        self::assertSame(0.0, $limiter->reserve(2, false), 'another chat is not affected');
    }

    public function testStateIsSharedBetweenInstances(): void
    {
        // Two instances stand for two PHP-FPM processes using the same file.
        $first = new FileRateLimiter($this->stateFile, globalPerSecond: 100, chatPerSecond: 2);
        $second = new FileRateLimiter($this->stateFile, globalPerSecond: 100, chatPerSecond: 2);

        self::assertSame(0.0, $first->reserve(1, false));
        self::assertSame(0.0, $second->reserve(1, false));
        self::assertGreaterThan(0.0, $first->reserve(1, false));
        self::assertGreaterThan(0.0, $second->reserve(1, false));
    }

    public function testGlobalLimitAppliesAcrossChats(): void
    {
        $limiter = new FileRateLimiter($this->stateFile, globalPerSecond: 2, chatPerSecond: 100);

        self::assertSame(0.0, $limiter->reserve(1, false));
        self::assertSame(0.0, $limiter->reserve(2, false));
        self::assertGreaterThan(0.0, $limiter->reserve(3, false));
    }

    public function testGroupLimitAppliesOnlyToGroups(): void
    {
        $limiter = new FileRateLimiter($this->stateFile, globalPerSecond: 100, chatPerSecond: 100, groupPerMinute: 2);

        self::assertSame(0.0, $limiter->reserve(-5, true));
        self::assertSame(0.0, $limiter->reserve(-5, true));
        self::assertGreaterThan(1.0, $limiter->reserve(-5, true), 'two per minute: the next token is ~30 s away');

        self::assertSame(0.0, $limiter->reserve(5, false));
        self::assertSame(0.0, $limiter->reserve(5, false));
        self::assertSame(0.0, $limiter->reserve(5, false), 'a private chat has no group limit');
    }

    public function testAnAttemptThatHasToWaitConsumesNothing(): void
    {
        $limiter = new FileRateLimiter($this->stateFile, globalPerSecond: 3, chatPerSecond: 1);

        self::assertSame(0.0, $limiter->reserve(1, false)); // global 3 -> 2
        self::assertGreaterThan(0.0, $limiter->reserve(1, false)); // blocked by the chat bucket
        self::assertSame(0.0, $limiter->reserve(2, false)); // global 2 -> 1
        self::assertSame(0.0, $limiter->reserve(3, false), 'the blocked attempt must not have taken a global token');
        self::assertGreaterThan(0.0, $limiter->reserve(4, false));
    }

    public function testCallsWithoutAChatOnlyUseTheGlobalBucket(): void
    {
        $limiter = new FileRateLimiter($this->stateFile, globalPerSecond: 2, chatPerSecond: 1);

        self::assertSame(0.0, $limiter->reserve(null, false));
        self::assertSame(0.0, $limiter->reserve(null, false));
        self::assertGreaterThan(0.0, $limiter->reserve(null, false));
    }

    public function testA429PenaltyIsSharedAndHonoured(): void
    {
        $first = new FileRateLimiter($this->stateFile);
        $second = new FileRateLimiter($this->stateFile);

        $first->onResponse(9, TelegramResponse::fromJson(
            '{"ok":false,"error_code":429,"description":"Too Many Requests","parameters":{"retry_after":5}}',
        ));

        $wait = $second->reserve(9, false);
        self::assertGreaterThan(4.0, $wait);
        self::assertLessThanOrEqual(5.0, $wait);
        self::assertSame(0.0, $second->reserve(10, false), 'the penalty is per chat');
    }

    public function testNon429ResponsesAreIgnored(): void
    {
        $limiter = new FileRateLimiter($this->stateFile);

        $limiter->onResponse(9, TelegramResponse::fromJson('{"ok":false,"error_code":400,"description":"Bad Request"}'));
        $limiter->onResponse(null, TelegramResponse::fromJson('{"ok":false,"error_code":429,"parameters":{"retry_after":5}}'));

        self::assertSame(0.0, $limiter->reserve(9, false));
    }

    public function testCorruptStateIsReplacedInsteadOfBreakingTheBot(): void
    {
        file_put_contents($this->stateFile, '{not json');

        $limiter = new FileRateLimiter($this->stateFile);

        self::assertSame(0.0, $limiter->reserve(1, false));
        self::assertIsArray(json_decode((string) file_get_contents($this->stateFile), true));
    }

    public function testIdleBucketsAreDroppedFromTheFile(): void
    {
        $limiter = new FileRateLimiter($this->stateFile, globalPerSecond: 10000, chatPerSecond: 1000);

        for ($chat = 1; $chat <= 20; $chat++) {
            $limiter->reserve($chat, false);
        }
        usleep(5000); // at 1000 tokens/s every chat bucket is full again after 1 ms
        $limiter->reserve(99, false);

        $state = json_decode((string) file_get_contents($this->stateFile), true);
        self::assertSame(['99'], array_map('strval', array_keys($state['chats'])));
    }

    public function testTheGroupBucketRefillsTwoPerMinuteAsConfigured(): void
    {
        $limiter = new FileRateLimiter($this->stateFile, globalPerSecond: 100, chatPerSecond: 100, groupPerMinute: 2);

        $limiter->reserve(-5, true);
        $limiter->reserve(-5, true);
        $wait = $limiter->reserve(-5, true);

        self::assertGreaterThan(29.0, $wait);
        self::assertLessThanOrEqual(30.0, $wait, '2 per minute = one token every 30 s');
        self::assertArrayHasKey('-5', $this->state()['groups'], 'the half-empty group bucket is kept in the file');
    }

    public function testA429WithoutRetryAfterPenalisesTheChatForAboutASecond(): void
    {
        $limiter = new FileRateLimiter($this->stateFile);
        $limiter->onResponse(9, TelegramResponse::fromJson('{"ok":false,"error_code":429,"description":"Too Many Requests"}'));

        $wait = $limiter->reserve(9, false);

        self::assertGreaterThan(0.5, $wait);
        self::assertLessThanOrEqual(1.0, $wait);
    }

    public function testBucketsRefillWithTimeAtTheConfiguredRate(): void
    {
        file_put_contents($this->stateFile, json_encode([
            'chats' => ['1' => ['tokens' => 0.0, 'ts' => microtime(true) - 0.6]],
        ]));
        $limiter = new FileRateLimiter($this->stateFile, globalPerSecond: 100, chatPerSecond: 2);

        self::assertSame(0.0, $limiter->reserve(1, false), '0.6 s at 2 per second gives 1.2 tokens');
    }

    public function testABucketThatIsStillEmptyReportsTheWaitUntilTheNextToken(): void
    {
        file_put_contents($this->stateFile, json_encode([
            'chats' => ['1' => ['tokens' => 0.0, 'ts' => microtime(true)]],
        ]));
        $limiter = new FileRateLimiter($this->stateFile, globalPerSecond: 100, chatPerSecond: 2);

        $wait = $limiter->reserve(1, false);

        self::assertGreaterThan(0.4, $wait);
        self::assertLessThanOrEqual(0.5, $wait);
    }

    public function testALimitOfZeroMeansNoWaitingInsteadOfAnError(): void
    {
        $limiter = new FileRateLimiter($this->stateFile, globalPerSecond: 100, chatPerSecond: 0.0);

        self::assertSame(0.0, $limiter->reserve(1, false));
    }

    public function testExpiredPenaltiesAreDroppedFromTheFile(): void
    {
        file_put_contents($this->stateFile, json_encode(['penalty' => ['1' => microtime(true) - 10, '2' => microtime(true) + 100]]));
        $limiter = new FileRateLimiter($this->stateFile);

        $limiter->reserve(3, false);

        self::assertSame(['2'], array_map('strval', array_keys($this->state()['penalty'])));
    }

    public function testTheDirectoryIsCreatedWithGroupWritablePermissions(): void
    {
        $dir = sys_get_temp_dir() . '/tgfw_rlperm_' . uniqid('', true);
        $previous = umask(0);
        try {
            new FileRateLimiter($dir . '/state.json');
        } finally {
            umask($previous);
        }

        try {
            self::assertSame(0775, fileperms($dir) & 0777);
        } finally {
            rmdir($dir);
        }
    }

    /** @return array<string, mixed> */
    private function state(): array
    {
        return json_decode((string) file_get_contents($this->stateFile), true);
    }

    public function testAcquireTakesATokenWithoutWaitingWhenTheBucketIsFull(): void
    {
        $limiter = new FileRateLimiter($this->stateFile);

        $start = microtime(true);
        $limiter->acquire(1, false);

        self::assertLessThan(0.5, microtime(true) - $start);
        self::assertGreaterThan(0.0, $limiter->reserve(1, false), 'acquire() consumed the chat token');
    }

    public function testStateDirectoryIsCreated(): void
    {
        $dir = sys_get_temp_dir() . '/tgfw_rl_dir_' . uniqid('', true);

        try {
            new FileRateLimiter($dir . '/nested/state.json');
            self::assertDirectoryExists($dir . '/nested');
        } finally {
            @rmdir($dir . '/nested');
            @rmdir($dir);
        }
    }

    public function testUncreatableDirectoryThrows(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'tgfw_notadir_');

        try {
            $this->expectException(ConfigException::class);
            new FileRateLimiter($file . '/sub/state.json');
        } finally {
            unlink($file);
        }
    }

    public function testConcurrentProcessesNeverExceedTheSharedBudget(): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open is not available.');
        }

        // Four real PHP processes race for a bucket of 2 tokens (refilling 2 per second).
        // They all wait for the same start time, so that they really contend for the file.
        $startAt = microtime(true) + 0.6;
        $script = sprintf(
            'require %s; $l = new Bazzastyle\BazzaBot\RateLimit\FileRateLimiter(%s, 1000, 2); '
            . 'while (microtime(true) < %s) { usleep(50); } '
            . '$granted = 0; for ($i = 0; $i < 25; $i++) { if ($l->reserve(1, false) === 0.0) { $granted++; } } echo $granted;',
            var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true),
            var_export($this->stateFile, true),
            var_export($startAt, true),
        );

        $processes = [];
        $pipes = [];
        for ($i = 0; $i < 4; $i++) {
            $processes[$i] = proc_open([PhpBinary::path(), '-r', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
        }

        $granted = 0;
        foreach ($processes as $i => $process) {
            $granted += (int) stream_get_contents($pipes[$i][1]);
            proc_close($process);
        }
        $elapsed = max(0.0, microtime(true) - $startAt);

        // 2 initial tokens plus whatever refilled while the processes ran.
        $upperBound = 2 + (int) ceil($elapsed * 2) + 1;
        self::assertGreaterThanOrEqual(2, $granted);
        self::assertLessThanOrEqual($upperBound, $granted, 'without the lock, concurrent processes would overspend the bucket');
    }
}
