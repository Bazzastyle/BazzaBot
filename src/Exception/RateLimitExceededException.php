<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Exception;

/**
 * Thrown when Telegram keeps responding 429 beyond the configured retry budget.
 */
class RateLimitExceededException extends BazzabotException
{
    /**
     * @param int|string $chatId Chat that was being rate limited.
     * @param int $attempts Number of attempts made before giving up.
     * @param int $retryAfter Seconds Telegram asked to wait (retry_after).
     */
    public function __construct(
        private readonly int|string $chatId,
        private readonly int $attempts,
        int $retryAfter,
    ) {
        parent::__construct(
            sprintf(
                'Rate limit exceeded for chat %s after %d attempt(s), Telegram asked to retry after %ds',
                (string) $chatId,
                $attempts,
                $retryAfter,
            ),
        );
    }

    /**
     * Returns the chat that hit the rate limit.
     *
     * @return int|string The chat id.
     */
    public function getChatId(): int|string
    {
        return $this->chatId;
    }

    /**
     * Returns how many attempts were made.
     *
     * @return int The number of attempts.
     */
    public function getAttempts(): int
    {
        return $this->attempts;
    }
}
