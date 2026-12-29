<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Log;

use Psr\Log\{AbstractLogger, LoggerInterface};

/**
 * Fans a single log call out to several loggers (typically FileLogger +
 * TelegramLogHandler).
 */
final class MultiLogger extends AbstractLogger
{
    /**
     * @param LoggerInterface[] $loggers Loggers that receive every entry.
     */
    public function __construct(private readonly array $loggers)
    {
    }

    /**
     * Forwards the entry to every wrapped logger.
     *
     * @param mixed $level PSR-3 level.
     * @param string|\Stringable $message Message, optionally with {placeholders}.
     * @param array<string, mixed> $context Log context.
     */
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        foreach ($this->loggers as $logger) {
            $logger->log($level, $message, $context);
        }
    }
}
