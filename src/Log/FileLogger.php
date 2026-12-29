<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Log;

use Bazzastyle\BazzaBot\Exception\ConfigException;
use Psr\Log\{AbstractLogger, LogLevel};

/**
 * Writes structured, Monolog-like lines to a file:
 * "[2026-07-19T10:00:00+02:00] bot.ERROR: message {"key":"value"}"
 *
 * With $retentionDays > 0 the log rotates daily: for "var/bot.log" the lines of 29 December 2026 go to
 * "var/bot-2026-12-29.log", and day files older than $retentionDays days are deleted. There is no rename
 * step, so any number of PHP-FPM workers and CLI processes can write at the same time without coordinating:
 * each one simply computes today's file name. Pruning runs when a process creates a new day's file.
 * With $retentionDays = 0 everything goes to $filePath, as before, and nothing is ever deleted.
 */
final class FileLogger extends AbstractLogger
{
    /** @var \Closure(): int */
    private readonly \Closure $clock;

    /**
     * @param string $filePath Log file; with rotation the date is inserted before the extension. Its directory
     *        is created when missing.
     * @param string $channel Channel name printed in every line.
     * @param string $minLevel Lowest PSR-3 level that is written.
     * @param int $retentionDays How many day files to keep (today included); 0 or less disables rotation.
     * @param \Closure|null $clock Called as fn(): int and returning the current Unix timestamp; null uses time(). For tests.
     * @throws ConfigException If the log directory cannot be created.
     */
    public function __construct(
        private readonly string $filePath,
        private readonly string $channel = 'bot',
        private readonly string $minLevel = LogLevel::DEBUG,
        private readonly int $retentionDays = 0,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? time(...);

        $dir = dirname($filePath);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new ConfigException(sprintf('Unable to create log directory: %s', $dir));
        }
    }

    /**
     * Returns the file that a line written now would go to.
     *
     * @return string $filePath without rotation, otherwise the file of the current day.
     */
    public function currentFilePath(): string
    {
        return $this->retentionDays > 0 ? $this->pathForDay($this->today()) : $this->filePath;
    }

    /**
     * Appends a line to the log file when $level reaches the minimum level.
     *
     * @param mixed $level PSR-3 level.
     * @param string|\Stringable $message Message, optionally with {placeholders}.
     * @param array<string, mixed> $context Interpolated into {placeholders} and appended as JSON.
     */
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $level = (string) $level;
        if (!LogSupport::atLeast($level, $this->minLevel)) {
            return;
        }

        $path = $this->currentFilePath();
        $isNewDay = $this->retentionDays > 0 && !is_file($path);

        file_put_contents($path, $this->formatLine($level, (string) $message, $context), FILE_APPEND | LOCK_EX);

        if ($isNewDay) {
            $this->prune();
        }
    }

    /**
     * Returns today's date as Y-m-d, in the PHP default time zone (the one printed in the lines).
     *
     * @return string The date.
     */
    private function today(): string
    {
        return date('Y-m-d', ($this->clock)());
    }

    /**
     * Builds the path of the file holding a given day: "dir/name-YYYY-MM-DD.ext".
     *
     * @param string $day Date as Y-m-d.
     * @return string The path.
     */
    private function pathForDay(string $day): string
    {
        $info = pathinfo($this->filePath);
        $extension = isset($info['extension']) ? '.' . $info['extension'] : '';

        return dirname($this->filePath) . '/' . $info['filename'] . '-' . $day . $extension;
    }

    /**
     * Deletes the day files that fall outside the retention window.
     *
     * Only files whose name is exactly "name-YYYY-MM-DD.ext" are considered, and the age comes from the
     * date in the name, so the plain "bot.log" of an earlier version and any other file are never touched.
     * Deleting a file another process already removed is harmless.
     */
    private function prune(): void
    {
        // The oldest day kept: today minus (retention - 1) calendar days.
        $cutoff = (new \DateTimeImmutable('@' . ($this->clock)()))
            ->setTimezone(new \DateTimeZone(date_default_timezone_get()))
            ->modify(sprintf('-%d days', $this->retentionDays - 1))
            ->format('Y-m-d');

        $name = pathinfo($this->filePath, PATHINFO_FILENAME);
        $regex = '/^' . preg_quote($name . '-', '/') . '(\d{4}-\d{2}-\d{2})' . preg_quote($this->extension(), '/') . '$/';

        $directory = dirname($this->filePath);
        foreach (@scandir($directory) ?: [] as $file) {
            if (preg_match($regex, $file, $m) === 1 && $m[1] < $cutoff) {
                @unlink($directory . '/' . $file);
            }
        }
    }

    /**
     * Returns the extension of the log file with its dot, or an empty string.
     *
     * @return string For example ".log".
     */
    private function extension(): string
    {
        $extension = pathinfo($this->filePath, PATHINFO_EXTENSION);

        return $extension === '' ? '' : '.' . $extension;
    }

    /**
     * Builds one log line: "[date] channel.LEVEL: message {context-json}".
     *
     * @param string $level PSR-3 level.
     * @param string $message Message, optionally with {placeholders}.
     * @param array<string, mixed> $context Raw context, sanitized before use.
     * @return string The line, terminated by a newline.
     */
    private function formatLine(string $level, string $message, array $context): string
    {
        $safeContext = LogSupport::sanitizeContext($context);
        $interpolated = $this->interpolate($message, $safeContext);
        $contextJson = $safeContext !== [] ? ' ' . json_encode($safeContext, JSON_UNESCAPED_SLASHES) : '';

        return sprintf(
            "[%s] %s.%s: %s%s\n",
            date('c'),
            $this->channel,
            strtoupper($level),
            $interpolated,
            $contextJson,
        );
    }

    /**
     * Replaces {key} placeholders in the message with the matching context values.
     *
     * @param string $message Message, optionally with {placeholders}.
     * @param array<string, scalar|null> $context Sanitized context.
     * @return string The message with placeholders replaced.
     */
    private function interpolate(string $message, array $context): string
    {
        if (!str_contains($message, '{')) {
            return $message;
        }

        $replace = [];
        foreach ($context as $key => $value) {
            $replace['{' . $key . '}'] = (string) $value;
        }

        return strtr($message, $replace);
    }
}
