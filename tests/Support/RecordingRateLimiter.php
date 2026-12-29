<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Support;

use Bazzastyle\BazzaBot\Http\TelegramResponse;
use Bazzastyle\BazzaBot\RateLimit\RateLimiterInterface;

/** Test double: never waits, only records how the client used the rate limiter. */
final class RecordingRateLimiter implements RateLimiterInterface
{
    /** @var array<int, array{chatId: int|string|null, isGroup: bool}> */
    public array $acquired = [];

    /** @var array<int, array{chatId: int|string|null, errorCode: int|null}> */
    public array $responses = [];

    public function acquire(int|string|null $chatId, bool $isGroup): void
    {
        $this->acquired[] = ['chatId' => $chatId, 'isGroup' => $isGroup];
    }

    public function onResponse(int|string|null $chatId, TelegramResponse $response): void
    {
        $this->responses[] = ['chatId' => $chatId, 'errorCode' => $response->errorCode];
    }
}
