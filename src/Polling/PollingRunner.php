<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Polling;

use Bazzastyle\BazzaBot\Http\TelegramClient;
use Bazzastyle\BazzaBot\Routing\{Context, Router};
use Bazzastyle\BazzaBot\Update\Update;
use Psr\Log\LoggerInterface;

/**
 * Long-polling runner: loops on getUpdates(), dispatching each update
 * through the same Router used by the webhook path. The offset is
 * persisted to a file after every processed update (atomic write via
 * temp-file + rename) so a crash/restart never reprocesses old updates.
 * Handles SIGINT/SIGTERM for a clean shutdown when pcntl is available.
 */
final class PollingRunner
{
    private bool $shouldStop = false;

    /**
     * @param TelegramClient $client Client used for getUpdates.
     * @param Router $router Router that receives every update.
     * @param LoggerInterface $logger Logger for failures.
     * @param string $offsetStoragePath File where the next offset is persisted.
     * @param int $limit Maximum updates per getUpdates call.
     * @param int $timeout Long-polling timeout in seconds.
     * @param array<int, string>|null $allowedUpdates Update types to receive; null keeps Telegram's default.
     */
    public function __construct(
        private readonly TelegramClient $client,
        private readonly Router $router,
        private readonly LoggerInterface $logger,
        private readonly string $offsetStoragePath,
        private readonly int $limit = 100,
        private readonly int $timeout = 30,
        private readonly ?array $allowedUpdates = null,
    ) {
    }

    /**
     * Runs the polling loop until stop() is called or SIGINT/SIGTERM is received.
     *
     * The offset is saved after each update, and exceptions thrown by handlers are
     * logged without interrupting the loop. A failed getUpdates is retried after 1 second.
     *
     * @throws \Bazzastyle\BazzaBot\Exception\RateLimitExceededException If Telegram keeps answering 429 to getUpdates beyond the retry budget.
     * @throws \JsonException If the getUpdates parameters cannot be JSON-encoded.
     */
    public function run(): void
    {
        $this->registerSignalHandlers();
        $offset = $this->loadOffset();

        while (!$this->shouldStop) {
            if (function_exists('pcntl_signal_dispatch')) {
                pcntl_signal_dispatch();
            }

            $response = $this->client->getUpdates(offset: $offset, limit: $this->limit, timeout: $this->timeout, allowed_updates: $this->allowedUpdates);

            if (!$response->ok) {
                $this->logger->error('getUpdates failed: {description}', ['description' => $response->description]);
                sleep(1);
                continue;
            }

            foreach ((array) $response->result as $rawUpdate) {
                if (!$rawUpdate instanceof \stdClass) {
                    continue;
                }

                $offset = (int) $rawUpdate->update_id + 1;

                try {
                    $update = Update::fromStdClass($rawUpdate);
                    $context = new Context($update, $this->client, $this->logger);
                    $this->router->dispatch($context);
                } catch (\Throwable $e) {
                    $this->logger->error('Handler exception while processing update {update_id}, it is skipped: {message}', [
                        'update_id' => $rawUpdate->update_id,
                        'message' => $e->getMessage(),
                        'exception' => $e,
                    ]);
                }

                $this->saveOffset($offset);
            }
        }
    }

    /**
     * Asks the loop to exit after the current iteration.
     */
    public function stop(): void
    {
        $this->shouldStop = true;
    }

    /**
     * Installs SIGINT/SIGTERM handlers calling stop(); does nothing when pcntl is unavailable.
     */
    private function registerSignalHandlers(): void
    {
        if (!function_exists('pcntl_signal') || !function_exists('pcntl_async_signals')) {
            return;
        }

        pcntl_async_signals(true);
        pcntl_signal(SIGINT, function (): void {
            $this->stop();
        });
        pcntl_signal(SIGTERM, function (): void {
            $this->stop();
        });
    }

    /**
     * Reads the persisted offset, returning 0 when the file is missing or invalid.
     *
     * @return int The stored offset, or 0.
     */
    private function loadOffset(): int
    {
        if (!is_file($this->offsetStoragePath)) {
            return 0;
        }

        $content = trim((string) file_get_contents($this->offsetStoragePath));

        return ctype_digit($content) ? (int) $content : 0;
    }

    /**
     * Persists the offset atomically (temporary file plus rename).
     *
     * @param int $offset Id of the next update to request (last processed update_id + 1).
     */
    private function saveOffset(int $offset): void
    {
        $dir = dirname($this->offsetStoragePath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $tmpPath = $this->offsetStoragePath . '.tmp';
        file_put_contents($tmpPath, (string) $offset, LOCK_EX);
        rename($tmpPath, $this->offsetStoragePath);
    }
}
