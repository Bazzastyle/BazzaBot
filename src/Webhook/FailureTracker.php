<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Webhook;

use Bazzastyle\BazzaBot\Exception\ConfigException;

/**
 * Bounds how many times Telegram may redeliver an update whose handler failed.
 *
 * When a webhook answers with a non-2xx status, Telegram redelivers the same
 * update. For a transient failure (database down for a second) that is what you
 * want; for a deterministic one (a bug triggered by that very update) it makes
 * the same update fail forever. This tracker counts failures per update_id in
 * small files, shared by all PHP processes, and says when to stop asking for
 * retries.
 *
 * The files are named after the numeric update_id only, hold a counter, and are
 * pruned after $ttlSeconds, so the directory stays small.
 */
final class FailureTracker
{
    /**
     * @param string $directory Where the counters live; created when missing.
     * @param int $maxRetries How many redeliveries to allow per update. 0 means never ask for a
     *        retry: the update is acknowledged after the first failure.
     * @param int $ttlSeconds Age after which a counter is deleted.
     * @throws ConfigException If the directory cannot be created.
     */
    public function __construct(
        private readonly string $directory,
        private readonly int $maxRetries = 3,
        private readonly int $ttlSeconds = 86400,
    ) {
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new ConfigException(sprintf('Unable to create webhook failure directory: %s', $directory));
        }
    }

    /**
     * Records one more failure of an update and tells whether Telegram should retry it.
     *
     * If the counter cannot be stored, it answers false: acknowledging the update
     * is safer than asking for retries that could never be bounded.
     *
     * @param int $updateId Telegram update_id.
     * @return bool True while the update is within its retry budget (answer with an error status),
     *         false once it must be acknowledged and dropped.
     */
    public function recordFailure(int $updateId): bool
    {
        if ($this->maxRetries <= 0) {
            return false;
        }

        $this->prune();

        $handle = @fopen($this->pathFor($updateId), 'c+');
        if ($handle === false) {
            return false;
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                return false;
            }

            $failures = (int) trim((string) stream_get_contents($handle)) + 1;
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) $failures);
            fflush($handle);
            flock($handle, LOCK_UN);
        } finally {
            fclose($handle);
        }

        return $failures <= $this->maxRetries;
    }

    /**
     * Returns how many failures were recorded for an update so far.
     *
     * @param int $updateId Telegram update_id.
     * @return int The failure count, 0 when none was recorded.
     */
    public function failures(int $updateId): int
    {
        $content = @file_get_contents($this->pathFor($updateId));

        return $content === false ? 0 : (int) trim($content);
    }

    /**
     * Forgets the failures of an update, called once it was processed successfully.
     *
     * @param int $updateId Telegram update_id.
     */
    public function clear(int $updateId): void
    {
        @unlink($this->pathFor($updateId));
    }

    /**
     * Returns the retry budget this tracker was configured with.
     *
     * @return int Maximum number of redeliveries per update.
     */
    public function getMaxRetries(): int
    {
        return $this->maxRetries;
    }

    /**
     * Builds the counter file path; update ids are integers, so the name is always safe.
     *
     * @param int $updateId Telegram update_id.
     * @return string Path of the counter file.
     */
    private function pathFor(int $updateId): string
    {
        return $this->directory . '/' . $updateId . '.failures';
    }

    /** Deletes counters older than the TTL, at most once a minute (marked by the directory mtime). */
    private function prune(): void
    {
        $marker = $this->directory . '/.pruned';
        if (is_file($marker) && time() - (int) filemtime($marker) < 60) {
            return;
        }

        touch($marker);

        foreach (glob($this->directory . '/*.failures') ?: [] as $file) {
            if (time() - (int) filemtime($file) > $this->ttlSeconds) {
                @unlink($file);
            }
        }
    }
}
