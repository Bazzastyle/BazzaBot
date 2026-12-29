<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Unit\Webhook;

use Bazzastyle\BazzaBot\Exception\ConfigException;
use Bazzastyle\BazzaBot\Webhook\FailureTracker;
use PHPUnit\Framework\TestCase;

final class FailureTrackerTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/tgfw_failures_' . uniqid('', true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/{,.}*', GLOB_BRACE) ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        @rmdir($this->directory);
    }

    public function testAllowsExactlyMaxRetriesRedeliveries(): void
    {
        $tracker = new FailureTracker($this->directory, 2);

        self::assertTrue($tracker->recordFailure(10), 'first failure: Telegram may retry');
        self::assertTrue($tracker->recordFailure(10), 'second failure: Telegram may retry');
        self::assertFalse($tracker->recordFailure(10), 'third failure: budget spent, drop it');
        self::assertSame(3, $tracker->failures(10));
    }

    public function testUpdatesAreCountedIndependently(): void
    {
        $tracker = new FailureTracker($this->directory, 1);

        self::assertTrue($tracker->recordFailure(1));
        self::assertTrue($tracker->recordFailure(2));
        self::assertFalse($tracker->recordFailure(1));
        self::assertSame(1, $tracker->failures(2));
    }

    public function testZeroRetriesAcknowledgesImmediatelyWithoutWritingAnything(): void
    {
        $tracker = new FailureTracker($this->directory, 0);

        self::assertFalse($tracker->recordFailure(5));
        self::assertSame(0, $tracker->failures(5));
    }

    public function testClearForgetsTheFailures(): void
    {
        $tracker = new FailureTracker($this->directory, 3);
        $tracker->recordFailure(8);

        $tracker->clear(8);

        self::assertSame(0, $tracker->failures(8));
        $tracker->clear(8); // clearing an unknown update is harmless
    }

    public function testExpiredCountersArePruned(): void
    {
        mkdir($this->directory, 0775, true);
        $old = $this->directory . '/99.failures';
        file_put_contents($old, '5');
        touch($old, time() - 7200);

        $tracker = new FailureTracker($this->directory, 3, 3600);
        $tracker->recordFailure(1);

        self::assertFileDoesNotExist($old);
    }

    public function testDirectoryThatCannotBeCreatedThrows(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'tgfw_notadir_');

        try {
            $this->expectException(ConfigException::class);
            new FailureTracker($file . '/sub', 3);
        } finally {
            unlink($file);
        }
    }
}
