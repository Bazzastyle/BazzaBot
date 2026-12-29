<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\RateLimit;

use Bazzastyle\BazzaBot\Exception\ConfigException;
use Bazzastyle\BazzaBot\Http\TelegramResponse;

/**
 * Telegram rate limiter whose state is shared by every PHP process through a
 * lock-protected JSON file.
 *
 * TelegramRateLimiter keeps its buckets in memory, which is enough for a single
 * long-running worker (polling) but useless under webhook + PHP-FPM, where each
 * request is a new process starting from full buckets. This limiter enforces the
 * same three limits (global per second, per chat per second, per group per
 * minute) and the same 429 penalty across all processes that use the same file.
 *
 * Use one file per bot token: the limits are per bot. The file only holds buckets
 * of recently active chats; idle ones are dropped, so it stays small.
 *
 * If the file cannot be read or locked while running, the limiter lets the
 * request through instead of blocking the bot: Telegram's own 429 answer, which
 * TelegramClient already handles, is the safety net.
 */
final class FileRateLimiter implements RateLimiterInterface
{
    /**
     * @param string $stateFile JSON state file; its directory is created when missing.
     * @param float $globalPerSecond Maximum requests per second across all chats.
     * @param float $chatPerSecond Maximum requests per second to a single chat.
     * @param float $groupPerMinute Maximum requests per minute to a single group.
     * @throws ConfigException If the state directory cannot be created.
     */
    public function __construct(
        private readonly string $stateFile,
        private readonly float $globalPerSecond = 30.0,
        private readonly float $chatPerSecond = 1.0,
        private readonly float $groupPerMinute = 20.0,
    ) {
        $dir = dirname($stateFile);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new ConfigException(sprintf('Unable to create rate limit state directory: %s', $dir));
        }
    }

    /**
     * Blocks until the global, per-chat and (for groups) per-group limits all allow a request,
     * then consumes one token from each of them.
     *
     * @param int|string|null $chatId Target chat, or null for calls not tied to a chat.
     * @param bool $isGroup Whether the chat is a group or supergroup.
     */
    public function acquire(int|string|null $chatId, bool $isGroup): void
    {
        while (($wait = $this->reserve($chatId, $isGroup)) > 0) {
            usleep((int) ceil($wait * 1_000_000));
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

        $until = microtime(true) + ($response->getRetryAfter() ?? 1);

        $this->withState(function (array $state, float $now) use ($chatId, $until): array {
            $state['penalty'][(string) $chatId] = $until;

            return $state;
        });
    }

    /**
     * Tries to take one token from every bucket that applies, atomically across processes.
     *
     * Nothing is consumed when any bucket is empty, so a caller that has to wait does not
     * hold back tokens other processes could use.
     *
     * @param int|string|null $chatId Target chat, or null for calls not tied to a chat.
     * @param bool $isGroup Whether the chat is a group or supergroup.
     * @return float 0.0 when a token was consumed; otherwise the seconds to wait before trying again.
     */
    public function reserve(int|string|null $chatId, bool $isGroup): float
    {
        $wait = 0.0;

        $this->withState(function (array $state, float $now) use ($chatId, $isGroup, &$wait): array {
            $key = $chatId === null ? null : (string) $chatId;

            if ($key !== null && isset($state['penalty'][$key])) {
                $remaining = (float) $state['penalty'][$key] - $now;
                if ($remaining > 0) {
                    $wait = $remaining;

                    return $state;
                }
                unset($state['penalty'][$key]);
            }

            $buckets = [['global', null, $this->globalPerSecond, $this->globalPerSecond]];
            if ($key !== null) {
                $buckets[] = ['chats', $key, $this->chatPerSecond, $this->chatPerSecond];
                if ($isGroup) {
                    $buckets[] = ['groups', $key, $this->groupPerMinute, $this->groupPerMinute / 60];
                }
            }

            $refilled = [];
            foreach ($buckets as [$section, $id, $capacity, $perSecond]) {
                $bucket = $this->bucketFor($state, $section, $id, $capacity, $now);
                $bucket['tokens'] = min($capacity, $bucket['tokens'] + ($now - $bucket['ts']) * $perSecond);
                $bucket['ts'] = $now;
                $refilled[] = [$section, $id, $bucket];

                if ($bucket['tokens'] < 1.0 && $perSecond > 0) {
                    $wait = max($wait, (1.0 - $bucket['tokens']) / $perSecond);
                }
            }

            foreach ($refilled as [$section, $id, $bucket]) {
                if ($wait <= 0) {
                    $bucket['tokens'] -= 1.0;
                }
                $this->storeBucket($state, $section, $id, $bucket);
            }

            return $state;
        });

        return $wait;
    }

    /**
     * Runs a read-modify-write cycle on the shared state under an exclusive lock.
     *
     * @param \Closure(array<string, mixed>, float): array<string, mixed> $mutator Receives the state and the
     *        current time, returns the state to store.
     */
    private function withState(\Closure $mutator): void
    {
        $handle = @fopen($this->stateFile, 'c+');
        if ($handle === false) {
            return;
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                return;
            }

            $decoded = json_decode((string) stream_get_contents($handle), true);
            $state = is_array($decoded) ? $decoded : [];
            $state += ['global' => null, 'chats' => [], 'groups' => [], 'penalty' => []];

            $now = microtime(true);
            // Encode before truncating: a failure here must not wipe the stored state, and it
            // must not throw either, since the limiter never takes the bot down.
            $json = json_encode($this->prune($mutator($state, $now), $now));

            if ($json !== false) {
                ftruncate($handle, 0);
                rewind($handle);
                fwrite($handle, $json);
                fflush($handle);
            }
            flock($handle, LOCK_UN);
        } finally {
            fclose($handle);
        }
    }

    /**
     * Reads a bucket from the state, or builds a full one when it does not exist yet.
     *
     * @param array<string, mixed> $state Current shared state.
     * @param string $section "global", "chats" or "groups".
     * @param string|null $id Chat id for the "chats" and "groups" sections, null for "global".
     * @param float $capacity Bucket capacity, used for a new bucket.
     * @param float $now Current time.
     * @return array{tokens: float, ts: float}
     */
    private function bucketFor(array $state, string $section, ?string $id, float $capacity, float $now): array
    {
        $bucket = $id === null ? $state[$section] : ($state[$section][$id] ?? null);

        if (!is_array($bucket) || !isset($bucket['tokens'], $bucket['ts'])) {
            return ['tokens' => $capacity, 'ts' => $now];
        }

        return ['tokens' => (float) $bucket['tokens'], 'ts' => (float) $bucket['ts']];
    }

    /**
     * Writes a bucket back into the state.
     *
     * @param array<string, mixed> $state Shared state, modified in place.
     * @param string $section "global", "chats" or "groups".
     * @param string|null $id Chat id for the "chats" and "groups" sections, null for "global".
     * @param array{tokens: float, ts: float} $bucket The bucket to store.
     */
    private function storeBucket(array &$state, string $section, ?string $id, array $bucket): void
    {
        if ($id === null) {
            $state[$section] = $bucket;
        } else {
            $state[$section][$id] = $bucket;
        }
    }

    /**
     * Drops what no longer matters: expired penalties and buckets that would be full again.
     *
     * @param array<string, mixed> $state Shared state.
     * @param float $now Current time.
     * @return array<string, mixed> The pruned state.
     */
    private function prune(array $state, float $now): array
    {
        foreach ($state['penalty'] as $chat => $until) {
            if ((float) $until <= $now) {
                unset($state['penalty'][$chat]);
            }
        }

        foreach (['chats' => [$this->chatPerSecond, $this->chatPerSecond], 'groups' => [$this->groupPerMinute, $this->groupPerMinute / 60]] as $section => [$capacity, $perSecond]) {
            foreach ($state[$section] as $chat => $bucket) {
                $tokens = (float) $bucket['tokens'] + ($now - (float) $bucket['ts']) * $perSecond;
                if ($tokens >= $capacity) {
                    unset($state[$section][$chat]);
                }
            }
        }

        return $state;
    }
}
