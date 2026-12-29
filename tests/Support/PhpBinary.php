<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Support;

/**
 * Locates a PHP executable usable for child processes.
 *
 * When the suite runs under phpdbg (coverage), PHP_BINARY is phpdbg, which would wait for
 * interactive input instead of running the script. In that case the sibling "php" is used.
 */
final class PhpBinary
{
    /**
     * Returns the path of a CLI-capable php executable.
     *
     * @return string Absolute path, or "php" to be resolved through PATH.
     */
    public static function path(): string
    {
        if (!str_contains(basename(PHP_BINARY), 'phpdbg')) {
            return PHP_BINARY;
        }

        $sibling = PHP_BINDIR . '/php';

        return is_executable($sibling) ? $sibling : 'php';
    }
}
