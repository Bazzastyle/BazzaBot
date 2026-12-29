<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot;

use Bazzastyle\BazzaBot\Auth\AdminList;
use Bazzastyle\BazzaBot\Config\Config;
use Bazzastyle\BazzaBot\Database\Connection;
use Bazzastyle\BazzaBot\Exception\ConfigException;
use Bazzastyle\BazzaBot\Http\TelegramClient;
use Bazzastyle\BazzaBot\Log\{FileLogger, MultiLogger, TelegramLogHandler};
use Bazzastyle\BazzaBot\Polling\PollingRunner;
use Bazzastyle\BazzaBot\RateLimit\{FileRateLimiter, RateLimiterInterface, TelegramRateLimiter};
use Bazzastyle\BazzaBot\Routing\Router;
use Bazzastyle\BazzaBot\Webhook\{FailureTracker, UpdateDeduplicator, WebhookHandler, WebhookValidator};
use Psr\Log\{LoggerInterface, LogLevel};

/**
 * Convenience facade: Bot::fromEnvFile() assembles Config/Logger/RateLimiter/
 * TelegramClient/Router/Connection/AdminList with sensible defaults. Every
 * assembled piece remains independently usable/instantiable — this class is
 * sugar, not a required entry point, and there is no DI container behind it.
 *
 * Supports several bots sharing one codebase and one .env via the optional
 * $tokenOverride parameter of fromEnvFile() (see its docblock).
 */
final class Bot
{
    /**
     * Private on purpose: instances are built through fromEnvFile().
     *
     * @param Config $config Parsed configuration (.env file plus real environment variables).
     * @param LoggerInterface $logger Combined logger (file, optionally Telegram).
     * @param TelegramClient $client Rate-limited Telegram Bot API client.
     * @param Router $router Update router; register handlers on it before dispatching.
     * @param Connection|null $database Database connection, or null when DB_DRIVER is not configured.
     * @param AdminList $admins Administrator allowlist read from ADMINS.
     * @param WebhookValidator $webhookValidator Secret token / IP allowlist validator used in webhook mode.
     * @param string $webhookFailureDirectory Directory holding the per-update failure counters of webhook mode.
     * @param int $webhookMaxRetries Redeliveries Telegram may attempt for an update whose handler failed;
     *        negative means unlimited (no tracking, every failure answers 500).
     * @param string $webhookDedupDirectory Directory holding the per-update deduplication records.
     * @param int $webhookDedupTtl Seconds a processed update is remembered; 0 disables deduplication.
     */
    private function __construct(
        public readonly Config $config,
        public readonly LoggerInterface $logger,
        public readonly TelegramClient $client,
        public readonly Router $router,
        public readonly ?Connection $database,
        public readonly AdminList $admins,
        private readonly WebhookValidator $webhookValidator,
        private readonly string $webhookFailureDirectory = '',
        private readonly int $webhookMaxRetries = -1,
        private readonly string $webhookDedupDirectory = '',
        private readonly int $webhookDedupTtl = 0,
    ) {
    }

    /**
     * Builds a fully wired Bot from a .env file.
     *
     * Assembles the logger, rate limiter, client, router, optional database
     * connection, admin list and webhook validator from the configuration.
     *
     * @param string $envPath Path to the .env file.
     * @param string|null $tokenOverride Use this token instead of TELEGRAM_BOT_TOKEN from
     *        $envPath. Lets several bots share one codebase and one .env while each has its
     *        own token, resolved per request (e.g. from ".../webhook.php?api=<token>").
     *        When null or empty, TELEGRAM_BOT_TOKEN is required from the .env file.
     * @return self The assembled bot.
     * @throws \Bazzastyle\BazzaBot\Exception\ConfigException If a required key is missing or the database driver is unavailable.
     * @throws \Bazzastyle\BazzaBot\Exception\DatabaseException If the database connection cannot be established.
     */
    public static function fromEnvFile(string $envPath, ?string $tokenOverride = null): self
    {
        $config = Config::fromEnvFile($envPath);

        $logPath = $config->getString('APP_LOG_PATH', 'var/bot.log');
        $debug = $config->getBool('APP_DEBUG', false);
        $fileLogger = new FileLogger(
            $logPath,
            'bot',
            $debug ? LogLevel::DEBUG : LogLevel::INFO,
            max(0, $config->getInt('LOG_RETENTION_DAYS', 7)),
        );

        $token = $tokenOverride !== null && $tokenOverride !== ''
            ? $tokenOverride
            : (string) $config->require('TELEGRAM_BOT_TOKEN');

        // Per-bot suffix for files shared between processes, so several bots using one .env
        // never mix their state. It is a hash: the token itself must never end up in a path.
        $botKey = substr(hash('sha256', $token), 0, 12);
        $stateDir = dirname($logPath);

        $rateLimiter = self::buildRateLimiter($config, $stateDir . '/rate_limit_' . $botKey . '.json');
        $apiEndpoint = $config->getString('TELEGRAM_API_ENDPOINT', 'https://api.telegram.org/bot');

        $loggers = [$fileLogger];

        $logChatId = $config->getString('TELEGRAM_LOG_CHAT_ID');
        if ($logChatId !== null && $logChatId !== '') {
            // The Telegram notifier is wired to a client that only logs to
            // file, never to the MultiLogger built below: if it referenced
            // itself, a sustained Telegram outage could recurse (a failed
            // notification gets logged, which triggers another failed
            // notification, and so on).
            $notifierClient = new TelegramClient($token, $rateLimiter, $fileLogger, $apiEndpoint);
            $chatId = is_numeric($logChatId) ? (int) $logChatId : $logChatId;
            $loggers[] = new TelegramLogHandler(
                $notifierClient,
                $chatId,
                $config->getString('TELEGRAM_LOG_LEVEL', LogLevel::CRITICAL),
            );
        }

        $logger = new MultiLogger($loggers);
        $client = new TelegramClient(
            $token,
            $rateLimiter,
            $logger,
            $apiEndpoint,
            retryServerErrors: $config->getBool('TELEGRAM_RETRY_SERVER_ERRORS', true),
        );

        $database = null;
        $driver = $config->getString('DB_DRIVER');
        if ($driver !== null && $driver !== '') {
            $database = Connection::fromConfig($config);
        }

        $webhookSecret = $config->getString('TELEGRAM_WEBHOOK_SECRET');
        if ($webhookSecret === null || $webhookSecret === '') {
            $logger->warning('TELEGRAM_WEBHOOK_SECRET is not set: webhook requests will not be authenticated.');
        }

        $validator = new WebhookValidator($webhookSecret, $config->getBool('TELEGRAM_ALLOWED_IP_CHECK', false));

        $commandPrefixes = array_values(array_filter(array_map(
            'trim',
            explode(',', $config->getString('COMMAND_PREFIXES', '/')),
        )));

        $admins = AdminList::fromConfig($config);

        return new self(
            $config,
            $logger,
            $client,
            new Router($commandPrefixes),
            $database,
            $admins,
            $validator,
            $stateDir . '/webhook_failures_' . $botKey,
            $config->getInt('WEBHOOK_MAX_RETRIES', 3),
            $stateDir . '/webhook_updates_' . $botKey,
            $config->getInt('WEBHOOK_DEDUP_TTL', 21600),
        );
    }

    /**
     * Handles one incoming webhook request and responds with a plain HTTP status.
     *
     * Validates the secret token and (optionally) the source IP, parses the update
     * and dispatches it through the router. Never exposes internal error details.
     * When a handler throws, Telegram is asked to redeliver the update at most
     * WEBHOOK_MAX_RETRIES times (default 3); after that it is logged and acknowledged. An update_id that
     * was already processed is ignored (WEBHOOK_DEDUP_TTL, default 6 hours, 0 disables).
     *
     * @param string|null $rawBody Raw request body; defaults to reading php://input.
     * @param string|null $secretHeader Value of the X-Telegram-Bot-Api-Secret-Token header.
     * @param string|null $sourceIp Real source IP, used only when the IP allowlist is enabled.
     * @return int The HTTP status code that was sent.
     */
    public function handleWebhook(?string $rawBody = null, ?string $secretHeader = null, ?string $sourceIp = null): int
    {
        $tracker = null;
        if ($this->webhookMaxRetries >= 0 && $this->webhookFailureDirectory !== '') {
            try {
                $tracker = new FailureTracker($this->webhookFailureDirectory, $this->webhookMaxRetries);
            } catch (ConfigException $e) {
                // Never take a working webhook down for this: fall back to the legacy behaviour.
                $this->logger->warning('Webhook retry limit disabled: {message}', ['message' => $e->getMessage()]);
            }
        }

        $deduplicator = null;
        if ($this->webhookDedupTtl > 0 && $this->webhookDedupDirectory !== '') {
            try {
                $deduplicator = new UpdateDeduplicator($this->webhookDedupDirectory, $this->webhookDedupTtl);
            } catch (ConfigException $e) {
                $this->logger->warning('Webhook deduplication disabled: {message}', ['message' => $e->getMessage()]);
            }
        }

        return (new WebhookHandler($this->client, $this->router, $this->webhookValidator, $this->logger, $tracker, $deduplicator))
            ->handle($rawBody, $secretHeader, $sourceIp);
    }

    /**
     * Chooses the rate limiter from RATE_LIMIT_STORAGE.
     *
     * "memory" (default) keeps the buckets in the current process: right for polling.
     * "file" shares them between all processes through a state file: right for
     * webhook + PHP-FPM, where every request is a new process.
     *
     * @param Config $config Configuration holding the RATE_LIMIT_* keys.
     * @param string $defaultStatePath State file used when RATE_LIMIT_STORAGE_PATH is not set.
     * @return RateLimiterInterface The configured limiter.
     * @throws ConfigException If RATE_LIMIT_STORAGE is unknown or the state directory cannot be created.
     */
    private static function buildRateLimiter(Config $config, string $defaultStatePath): RateLimiterInterface
    {
        $global = (float) $config->getInt('RATE_LIMIT_GLOBAL_PER_SECOND', 30);
        $chat = (float) $config->getInt('RATE_LIMIT_CHAT_PER_SECOND', 1);
        $group = (float) $config->getInt('RATE_LIMIT_GROUP_PER_MINUTE', 20);

        $storage = strtolower($config->getString('RATE_LIMIT_STORAGE', 'memory'));

        return match ($storage) {
            'memory', '' => new TelegramRateLimiter($global, $chat, $group),
            'file' => new FileRateLimiter(
                $config->getString('RATE_LIMIT_STORAGE_PATH') ?: $defaultStatePath,
                $global,
                $chat,
                $group,
            ),
            default => throw new ConfigException(sprintf('Unknown RATE_LIMIT_STORAGE "%s" (expected "memory" or "file")', $storage)),
        };
    }

    /**
     * Runs the long-polling loop until the process is stopped.
     *
     * Dispatches every update through the same router used for webhooks.
     *
     * @param string|null $offsetStoragePath File where the last processed update offset is persisted;
     *        defaults to "polling.offset" next to the configured log file.
     * @throws \Bazzastyle\BazzaBot\Exception\RateLimitExceededException If Telegram keeps answering 429 to getUpdates beyond the retry budget.
     * @throws \JsonException If the getUpdates parameters cannot be JSON-encoded.
     */
    public function runPolling(?string $offsetStoragePath = null): void
    {
        $path = $offsetStoragePath ?? dirname($this->config->getString('APP_LOG_PATH', 'var/bot.log')) . '/polling.offset';
        (new PollingRunner($this->client, $this->router, $this->logger, $path))->run();
    }
}
