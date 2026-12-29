<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\RateLimit;

use Bazzastyle\BazzaBot\Http\TelegramResponse;

/**
 * Enforces the three limits documented by Telegram
 * (https://core.telegram.org/bots/faq#my-bot-is-hitting-limits-how-do-i-avoid-this):
 * a global cap, a per-chat cap, and a per-group cap. Also honours the
 * `retry_after` Telegram returns on HTTP 429 by freezing the offending
 * chat for that many seconds.
 */
final class TelegramRateLimiter implements RateLimiterInterface
{
    private readonly TokenBucket $global;

    /** @var array<int|string, TokenBucket> */
    private array $perChat = [];

    /** @var array<int|string, TokenBucket> */
    private array $perGroup = [];

    /** @var array<int|string, float> chatId => microtime until which sending is paused */
    private array $penaltyUntil = [];

    /**
     * @param float $globalPerSecond Maximum requests per second across all chats.
     * @param float $chatPerSecond Maximum requests per second to a single chat.
     * @param float $groupPerMinute Maximum requests per minute to a single group.
     */
    public function __construct(
        private readonly float $globalPerSecond = 30.0,
        private readonly float $chatPerSecond = 1.0,
        private readonly float $groupPerMinute = 20.0,
    ) {
        $this->global = new TokenBucket($this->globalPerSecond, $this->globalPerSecond);
    }

    /**
     * Blocks until the global, per-chat and (for groups) per-group limits all allow a request.
     *
     * A penalty set by a previous 429 for the same chat is waited out first.
     *
     * @param int|string|null $chatId Target chat, or null for calls not tied to a chat.
     * @param bool $isGroup Whether the chat is a group or supergroup.
     */
    public function acquire(int|string|null $chatId, bool $isGroup): void
    {
        if ($chatId !== null) {
            $this->waitOutPenalty($chatId);
        }

        $this->global->waitAndConsume();

        if ($chatId === null) {
            return;
        }

        $this->chatBucket($chatId)->waitAndConsume();

        if ($isGroup) {
            $this->groupBucket($chatId)->waitAndConsume();
        }
    }

    /**
     * Records a penalty window for the chat when the response is a 429, using retry_after (1 second if absent).
     *
     * @param int|string|null $chatId Chat the request was sent to.
     * @param TelegramResponse $response Telegram's answer.
     */
    public function onResponse(int|string|null $chatId, TelegramResponse $response): void
    {
        if ($chatId === null || !$response->isRateLimited()) {
            return;
        }

        $retryAfter = $response->getRetryAfter() ?? 1;
        $this->penaltyUntil[$chatId] = microtime(true) + $retryAfter;
    }

    /**
     * Sleeps for the remaining penalty of the chat, if any, then clears it.
     *
     * @param int|string $chatId Chat whose penalty is waited out.
     */
    private function waitOutPenalty(int|string $chatId): void
    {
        $until = $this->penaltyUntil[$chatId] ?? null;
        if ($until === null) {
            return;
        }

        $remaining = $until - microtime(true);
        if ($remaining > 0) {
            usleep((int) ceil($remaining * 1_000_000));
        }

        unset($this->penaltyUntil[$chatId]);
    }

    /**
     * Returns the per-chat bucket, creating it on first use.
     *
     * @param int|string $chatId Chat the bucket belongs to.
     * @return TokenBucket The bucket of the chat.
     */
    private function chatBucket(int|string $chatId): TokenBucket
    {
        return $this->perChat[$chatId] ??= new TokenBucket($this->chatPerSecond, $this->chatPerSecond);
    }

    /**
     * Returns the per-group bucket, creating it on first use.
     *
     * @param int|string $chatId Group the bucket belongs to.
     * @return TokenBucket The bucket of the group.
     */
    private function groupBucket(int|string $chatId): TokenBucket
    {
        return $this->perGroup[$chatId] ??= new TokenBucket($this->groupPerMinute, $this->groupPerMinute / 60);
    }
}
