<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Webhook;

use Bazzastyle\BazzaBot\Exception\ConfigException;

/**
 * Makes webhook handling idempotent: an update_id is processed once, even when Telegram
 * delivers it twice (a retry after a slow answer, or two deliveries racing each other).
 *
 * Each update has a small state file, serialised with flock so that PHP-FPM workers agree:
 *
 *   claim()    - "I am going to process this update": false when it was already processed, or when
 *                another worker is processing it right now (and has not been silent for too long).
 *   complete() - processing finished (also used for updates dropped after their retry budget).
 *   release()  - processing failed and Telegram will redeliver: the next delivery is allowed through.
 *
 * Claims left behind by a worker that died (kill -9, out of memory) expire after $claimTimeoutSeconds.
 * Ordinary fatal errors and timeouts are covered by a shutdown function that releases the claims
 * still pending in the process. Whenever the state cannot be read or written the update is let
 * through: processing it twice is better than losing it.
 */
final class UpdateDeduplicator
{
    /** @var array<int, true> Claims taken by this process and not yet completed or released. */
    private array $pending = [];

    private bool $shutdownRegistered = false;

    /**
     * @param string $directory Where the state files live; created when missing.
     * @param int $ttlSeconds Age after which the record of a processed update is deleted.
     * @param int $claimTimeoutSeconds How long a claim without a verdict blocks duplicates.
     * @throws ConfigException If the directory cannot be created.
     */
    public function __construct(
        private readonly string $directory,
        private readonly int $ttlSeconds = 21600,
        private readonly int $claimTimeoutSeconds = 60,
    ) {
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new ConfigException(sprintf('Unable to create webhook deduplication directory: %s', $directory));
        }
    }

    /**
     * Tries to take the right to process an update.
     *
     * @param int $updateId Telegram update_id.
     * @return bool True when the caller must process the update, false when it is a duplicate.
     */
    public function claim(int $updateId): bool
    {
        $this->prune();

        $handle = @fopen($this->pathFor($updateId), 'c+');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            return true;
        }

        try {
            $state = explode(' ', trim((string) stream_get_contents($handle)));
            $kind = $state[0];
            $since = (int) ($state[1] ?? 0);

            if ($kind === 'done') {
                return false;
            }

            if ($kind === 'claimed' && time() - $since <= $this->claimTimeoutSeconds) {
                return false;
            }

            $this->write($handle, 'claimed');
            $this->remember($updateId);

            return true;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Records that an update was processed (or deliberately dropped): later deliveries are duplicates.
     *
     * @param int $updateId Telegram update_id.
     */
    public function complete(int $updateId): void
    {
        unset($this->pending[$updateId]);
        $this->store($updateId, 'done');
    }

    /**
     * Gives up a claim after a failure, so that the redelivery Telegram will attempt is processed.
     *
     * @param int $updateId Telegram update_id.
     */
    public function release(int $updateId): void
    {
        unset($this->pending[$updateId]);
        @unlink($this->pathFor($updateId));
    }

    /**
     * Releases every claim this process still holds; runs at shutdown to cover fatal errors and timeouts.
     *
     */
    public function releasePending(): void
    {
        foreach (array_keys($this->pending) as $updateId) {
            $this->release($updateId);
        }
    }

    /**
     * Remembers a claim and makes sure it is released if the process dies without a verdict.
     *
     * @param int $updateId Telegram update_id.
     */
    private function remember(int $updateId): void
    {
        $this->pending[$updateId] = true;

        if (!$this->shutdownRegistered) {
            $this->shutdownRegistered = true;
            register_shutdown_function($this->releasePending(...));
        }
    }

    /**
     * Overwrites the state file of an update under its lock.
     *
     * @param int $updateId Telegram update_id.
     * @param string $kind "claimed" or "done".
     */
    private function store(int $updateId, string $kind): void
    {
        $handle = @fopen($this->pathFor($updateId), 'c+');
        if ($handle === false) {
            return;
        }

        if (flock($handle, LOCK_EX)) {
            $this->write($handle, $kind);
            flock($handle, LOCK_UN);
        }

        fclose($handle);
    }

    /**
     * Replaces the content of a locked state file.
     *
     * @param resource $handle Open, locked state file.
     * @param string $kind "claimed" or "done".
     */
    private function write($handle, string $kind): void
    {
        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, $kind . ' ' . time());
        fflush($handle);
    }

    /**
     * Builds the state file path; update ids are integers, so the name is always safe.
     *
     * @param int $updateId Telegram update_id.
     * @return string Path of the state file.
     */
    private function pathFor(int $updateId): string
    {
        return $this->directory . '/' . $updateId . '.update';
    }

    /** Deletes records older than the TTL, at most once a minute (marked by the mtime of a marker file). */
    private function prune(): void
    {
        $marker = $this->directory . '/.pruned';
        if (is_file($marker) && time() - (int) filemtime($marker) < 60) {
            return;
        }

        touch($marker);

        foreach (glob($this->directory . '/*.update') ?: [] as $file) {
            if (time() - (int) filemtime($file) > $this->ttlSeconds) {
                @unlink($file);
            }
        }
    }
}
