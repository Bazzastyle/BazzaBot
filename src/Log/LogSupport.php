<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Log;

use Psr\Log\LogLevel;

/**
 * Small internal helpers shared by FileLogger and TelegramLogHandler:
 * PSR-3 level ordering, and making log context safe to serialize (never
 * dump a raw Throwable/object into JSON or HTML output).
 */
final class LogSupport
{
    private const PRIORITIES = [
        LogLevel::EMERGENCY => 0,
        LogLevel::ALERT => 1,
        LogLevel::CRITICAL => 2,
        LogLevel::ERROR => 3,
        LogLevel::WARNING => 4,
        LogLevel::NOTICE => 5,
        LogLevel::INFO => 6,
        LogLevel::DEBUG => 7,
    ];

    /**
     * Not instantiable: static helpers only.
     */
    private function __construct()
    {
    }

    /**
     * Tells whether $level is at least as severe as $minLevel.
     *
     * @param string $level PSR-3 level of the entry.
     * @param string $minLevel Lowest PSR-3 level that passes.
     * @return bool True if $level is at least as severe as $minLevel.
     */
    public static function atLeast(string $level, string $minLevel): bool
    {
        return self::priority($level) <= self::priority($minLevel);
    }

    /**
     * Returns the numeric severity of a PSR-3 level (lower is more severe); unknown levels count as "info".
     *
     * @param string $level PSR-3 level.
     * @return int Severity rank, 0 (emergency) to 7 (debug).
     */
    private static function priority(string $level): int
    {
        return self::PRIORITIES[$level] ?? self::PRIORITIES[LogLevel::INFO];
    }

    /**
     * Reduces context values to scalars so they can always be serialized.
     *
     * Throwables become "Class: message", Stringables are cast, other objects and
     * arrays become their type name in parentheses.
     *
     * @param array<string, mixed> $context Raw context.
     * @return array<string, scalar|null>
     */
    public static function sanitizeContext(array $context): array
    {
        $out = [];
        foreach ($context as $key => $value) {
            $out[$key] = match (true) {
                $value instanceof \Throwable => sprintf('%s: %s', $value::class, $value->getMessage()),
                is_scalar($value) || $value === null => $value,
                $value instanceof \Stringable => (string) $value,
                default => '(' . get_debug_type($value) . ')',
            };
        }

        return $out;
    }
}
