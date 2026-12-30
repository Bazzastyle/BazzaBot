<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Unit\RateLimit;

use Bazzastyle\BazzaBot\Http\TelegramResponse;
use Bazzastyle\BazzaBot\RateLimit\TelegramRateLimiter;
use PHPUnit\Framework\TestCase;

final class TelegramRateLimiterTest extends TestCase
{
    public function testRequestsWithinLimitsDoNotBlock(): void
    {
        $limiter = new TelegramRateLimiter(100.0, 100.0, 100.0);

        $start = microtime(true);
        $limiter->acquire(null, false);
        $limiter->acquire(1, false);
        $limiter->acquire(-100, true);

        self::assertLessThan(1.0, microtime(true) - $start);
    }

    public function testPerChatLimitDelaysSecondRequest(): void
    {
        // 2 per second: the bucket holds 2 tokens and refills one every 0.5 s, so even a
        // slow machine needs more than 0.4 s between the burst and the third call to hide the wait.
        $limiter = new TelegramRateLimiter(1000.0, 2.0, 1000.0);
        for ($i = 0; $i < 2; $i++) {
            $limiter->acquire(5, false);
        }

        $start = microtime(true);
        $limiter->acquire(5, false);

        self::assertGreaterThan(0.1, microtime(true) - $start);
    }

    public function testGroupBucketIsSharedByGroupRequests(): void
    {
        $limiter = new TelegramRateLimiter(1000.0, 1000.0, 60.0);
        $start = microtime(true);
        for ($i = 0; $i < 3; $i++) {
            $limiter->acquire(-1, true);
        }

        self::assertLessThan(1.5, microtime(true) - $start);
    }

    public function testRateLimitedResponseFreezesTheChat(): void
    {
        $limiter = new TelegramRateLimiter(1000.0, 1000.0, 1000.0);
        $limiter->onResponse(7, new TelegramResponse(false, null, 429, 'Too Many Requests', ['retry_after' => 1]));
        $limiter->onResponse(8, new TelegramResponse(false, null, 400, 'Bad Request'));
        $limiter->onResponse(null, new TelegramResponse(false, null, 429, 'Too Many Requests'));

        $start = microtime(true);
        $limiter->acquire(8, false);
        self::assertLessThan(0.8, microtime(true) - $start, 'other chats are not penalised');

        $start = microtime(true);
        $limiter->acquire(7, false);
        self::assertGreaterThan(0.5, microtime(true) - $start);

        $start = microtime(true);
        $limiter->acquire(7, false);
        self::assertLessThan(0.8, microtime(true) - $start, 'penalty is cleared after being waited out');
    }

    public function testA429WithoutRetryAfterPenalisesTheChatForAboutASecond(): void
    {
        $limiter = new TelegramRateLimiter();
        $limiter->onResponse(5, TelegramResponse::fromJson('{"ok":false,"error_code":429,"description":"Too Many Requests"}'));

        $until = (new \ReflectionProperty($limiter, 'penaltyUntil'))->getValue($limiter)[5];

        self::assertGreaterThan(microtime(true) + 0.5, $until);
        self::assertLessThanOrEqual(microtime(true) + 1.0, $until);
    }
}
