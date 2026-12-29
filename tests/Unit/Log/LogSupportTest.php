<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Unit\Log;

use Bazzastyle\BazzaBot\Log\LogSupport;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;

final class LogSupportTest extends TestCase
{
    public function testAtLeastComparesSeverity(): void
    {
        self::assertTrue(LogSupport::atLeast(LogLevel::ERROR, LogLevel::WARNING));
        self::assertTrue(LogSupport::atLeast(LogLevel::WARNING, LogLevel::WARNING));
        self::assertFalse(LogSupport::atLeast(LogLevel::DEBUG, LogLevel::WARNING));
        // unknown levels count as "info"
        self::assertTrue(LogSupport::atLeast('weird', LogLevel::INFO));
        self::assertFalse(LogSupport::atLeast('weird', LogLevel::WARNING));
    }

    public function testSanitizeContextReducesEverythingToScalars(): void
    {
        $out = LogSupport::sanitizeContext([
            'e' => new \RuntimeException('bad'),
            'n' => 5,
            'null' => null,
            's' => new class implements \Stringable {
                public function __toString(): string
                {
                    return 'str';
                }
            },
            'arr' => [1],
            'obj' => new \stdClass(),
        ]);

        self::assertSame('RuntimeException: bad', $out['e']);
        self::assertSame(5, $out['n']);
        self::assertNull($out['null']);
        self::assertSame('str', $out['s']);
        self::assertSame('(array)', $out['arr']);
        self::assertSame('(stdClass)', $out['obj']);
    }
}
