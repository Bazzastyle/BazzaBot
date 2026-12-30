<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Unit\Webhook;

use Bazzastyle\BazzaBot\Exception\ConfigException;
use Bazzastyle\BazzaBot\Http\TelegramClient;
use Bazzastyle\BazzaBot\RateLimit\TelegramRateLimiter;
use Bazzastyle\BazzaBot\Routing\{Context, Router};
use Bazzastyle\BazzaBot\Tests\Support\PhpBinary;
use Bazzastyle\BazzaBot\Webhook\{FailureTracker, UpdateDeduplicator, WebhookHandler, WebhookValidator};
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class UpdateDeduplicatorTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/tgfw_dedup_' . uniqid('', true);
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

    public function testFirstClaimWinsAndACompletedUpdateIsADuplicate(): void
    {
        $d = new UpdateDeduplicator($this->directory);

        self::assertTrue($d->claim(1));
        $d->complete(1);
        self::assertFalse($d->claim(1));
        self::assertTrue($d->claim(2), 'other updates are unaffected');
    }

    public function testAnUpdateBeingProcessedIsADuplicateForAnotherWorker(): void
    {
        $first = new UpdateDeduplicator($this->directory);
        $second = new UpdateDeduplicator($this->directory);

        self::assertTrue($first->claim(5));
        self::assertFalse($second->claim(5));
    }

    public function testReleaseLetsTheRedeliveryThrough(): void
    {
        $d = new UpdateDeduplicator($this->directory);

        $d->claim(5);
        $d->release(5);

        self::assertTrue($d->claim(5));
    }

    public function testReleasePendingGivesBackEveryClaimThisProcessStillHolds(): void
    {
        $d = new UpdateDeduplicator($this->directory);
        $other = new UpdateDeduplicator($this->directory);

        $d->claim(1);
        $d->claim(2);
        $d->claim(3);
        $d->complete(3);

        $d->releasePending();

        self::assertTrue($other->claim(1), 'a claim without a verdict is released');
        self::assertTrue($other->claim(2));
        self::assertFalse($other->claim(3), 'a completed update stays a duplicate');
    }

    public function testAStaleClaimIsTakenOver(): void
    {
        mkdir($this->directory);
        file_put_contents($this->directory . '/9.update', 'claimed ' . (time() - 3600));
        $d = new UpdateDeduplicator($this->directory, 21600, 60);

        self::assertTrue($d->claim(9), 'the worker that held it must have died');
    }

    public function testAFreshClaimIsNotTakenOver(): void
    {
        mkdir($this->directory);
        file_put_contents($this->directory . '/9.update', 'claimed ' . time());

        self::assertFalse((new UpdateDeduplicator($this->directory, 21600, 60))->claim(9));
    }

    public function testOldRecordsArePrunedButRecentOnesKept(): void
    {
        mkdir($this->directory);
        file_put_contents($this->directory . '/1.update', 'done 1');
        touch($this->directory . '/1.update', time() - 7200);
        file_put_contents($this->directory . '/2.update', 'done ' . time());

        $d = new UpdateDeduplicator($this->directory, 3600);
        $d->claim(3);

        self::assertFileDoesNotExist($this->directory . '/1.update');
        self::assertFileExists($this->directory . '/2.update');
    }

    public function testAnUnwritableStateLetsTheUpdateThrough(): void
    {
        $d = new UpdateDeduplicator($this->directory);
        // A directory where the state file should be makes fopen() fail.
        mkdir($this->directory . '/7.update');

        self::assertTrue($d->claim(7), 'processing twice beats losing the update');
        rmdir($this->directory . '/7.update');
    }

    public function testUnusableDirectoryThrows(): void
    {
        $this->expectException(ConfigException::class);

        new UpdateDeduplicator('/proc/nonexistent/tgfw');
    }

    public function testExactlyOneOfManyConcurrentProcessesWins(): void
    {
        mkdir($this->directory);
        $script = sprintf(
            'require %s; $d = new Bazzastyle\BazzaBot\Webhook\UpdateDeduplicator(%s); '
            . 'while (microtime(true) < (float) $argv[1]) { usleep(200); } if ($d->claim(42)) { echo "WIN"; $d->complete(42); } else { echo "LOSE"; }',
            var_export(__DIR__ . '/../../../vendor/autoload.php', true),
            var_export($this->directory, true),
        );

        $start = microtime(true) + 1.0;
        $processes = [];
        for ($i = 0; $i < 6; $i++) {
            $processes[$i] = proc_open([PhpBinary::path(), '-r', $script, (string) $start], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
        }

        $outputs = [];
        foreach ($processes as $i => $process) {
            $outputs[] = stream_get_contents($pipes[$i][1]);
            proc_close($process);
        }

        self::assertSame(1, count(array_filter($outputs, static fn (string $o): bool => $o === 'WIN')), implode(',', $outputs));
        self::assertSame(5, count(array_filter($outputs, static fn (string $o): bool => $o === 'LOSE')), implode(',', $outputs));
    }

    public function testAClaimAbandonedByADyingProcessIsReleasedAtShutdown(): void
    {
        mkdir($this->directory);
        $script = sprintf(
            'require %s; $d = new Bazzastyle\BazzaBot\Webhook\UpdateDeduplicator(%s); $d->claim(77); exit(1);',
            var_export(__DIR__ . '/../../../vendor/autoload.php', true),
            var_export($this->directory, true),
        );
        $process = proc_open([PhpBinary::path(), '-r', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        stream_get_contents($pipes[1]);
        proc_close($process);

        self::assertTrue((new UpdateDeduplicator($this->directory))->claim(77), 'the redelivery is processed');
    }

    public function testACompletedUpdateIsStoredAsDoneNotJustLeftClaimed(): void
    {
        // With a negative timeout every claim expires at once: only a stored "done" can block a duplicate.
        $d = new UpdateDeduplicator($this->directory, 21600, -1);

        self::assertTrue($d->claim(1));
        self::assertTrue($d->claim(1), 'control: a bare claim expires immediately with this timeout');

        $d->complete(1);

        self::assertFalse($d->claim(1));
    }

    public function testCompleteReplacesTheClaimInTheStateFile(): void
    {
        $d = new UpdateDeduplicator($this->directory);
        $d->claim(3);

        $d->complete(3);

        self::assertMatchesRegularExpression('/^done \d{10}$/', (string) file_get_contents($this->directory . '/3.update'));
    }

    public function testATakenOverClaimRewritesTheWholeStateFile(): void
    {
        mkdir($this->directory);
        file_put_contents($this->directory . '/4.update', 'claimed ' . (time() - 3600) . '  leftover');

        (new UpdateDeduplicator($this->directory))->claim(4);

        self::assertMatchesRegularExpression('/^claimed \d{10}$/', (string) file_get_contents($this->directory . '/4.update'));
    }

    public function testAStateWithTrailingWhitespaceIsStillRecognised(): void
    {
        mkdir($this->directory);
        file_put_contents($this->directory . '/6.update', "done\n");

        self::assertFalse((new UpdateDeduplicator($this->directory))->claim(6));
    }

    public function testTheDirectoryIsCreatedWithGroupWritablePermissions(): void
    {
        $previous = umask(0);
        try {
            new UpdateDeduplicator($this->directory);
        } finally {
            umask($previous);
        }

        self::assertSame(0775, fileperms($this->directory) & 0777);
    }

    public function testPruningRunsAtMostOncePerMinute(): void
    {
        mkdir($this->directory);
        file_put_contents($this->directory . '/1.update', 'done 1');
        touch($this->directory . '/1.update', time() - 7200);
        touch($this->directory . '/.pruned'); // pruned a moment ago

        (new UpdateDeduplicator($this->directory, 3600))->claim(2);

        self::assertFileExists($this->directory . '/1.update', 'the marker says it was just pruned');
    }

    public function testPruningRunsAgainOnceTheMarkerIsOlderThanAMinute(): void
    {
        mkdir($this->directory);
        file_put_contents($this->directory . '/1.update', 'done 1');
        touch($this->directory . '/1.update', time() - 7200);
        touch($this->directory . '/.pruned', time() - 120);

        (new UpdateDeduplicator($this->directory, 3600))->claim(2);

        self::assertFileDoesNotExist($this->directory . '/1.update');
        self::assertGreaterThan(time() - 30, filemtime($this->directory . '/.pruned'), 'the marker is refreshed');
    }

    public function testThePruneMarkerLivesInTheStateDirectory(): void
    {
        (new UpdateDeduplicator($this->directory))->claim(1);

        self::assertFileExists($this->directory . '/.pruned');
    }

    public function testTheDefaultClaimTimeoutIsAboutAMinute(): void
    {
        mkdir($this->directory);
        file_put_contents($this->directory . '/1.update', 'claimed ' . (time() - 30));
        file_put_contents($this->directory . '/2.update', 'claimed ' . (time() - 90));
        $d = new UpdateDeduplicator($this->directory);

        self::assertFalse($d->claim(1), 'claimed 30 s ago: still being processed');
        self::assertTrue($d->claim(2), 'claimed 90 s ago: the worker is gone');
    }

    // -- Through the WebhookHandler -------------------------------------------

    public function testHandlerRunsAnUpdateOnlyOnce(): void
    {
        $runs = 0;
        $handler = $this->handler(function () use (&$runs): void {
            $runs++;
        });

        self::assertSame(200, $handler->handle($this->body(10)));
        self::assertSame(200, $handler->handle($this->body(10)), 'duplicates are acknowledged');
        self::assertSame(1, $runs);

        self::assertSame(200, $handler->handle($this->body(11)));
        self::assertSame(2, $runs, 'a different update_id still runs');
    }

    public function testAFailedUpdateIsProcessedAgainOnRedelivery(): void
    {
        $runs = 0;
        $handler = $this->handler(function () use (&$runs): void {
            $runs++;
            if ($runs === 1) {
                throw new \RuntimeException('transient');
            }
        });

        self::assertSame(500, $handler->handle($this->body(20)));
        self::assertSame(200, $handler->handle($this->body(20)));
        self::assertSame(2, $runs, 'the retry Telegram asked for is not mistaken for a duplicate');
        self::assertSame(200, $handler->handle($this->body(20)));
        self::assertSame(2, $runs, 'but once it succeeded it is');
    }

    public function testADroppedUpdateIsNotRunAgain(): void
    {
        $runs = 0;
        $handler = $this->handler(function () use (&$runs): void {
            $runs++;
            throw new \RuntimeException('always');
        }, new FailureTracker($this->directory . '_f', 0));

        self::assertSame(200, $handler->handle($this->body(30)), 'dropped and acknowledged');
        self::assertSame(200, $handler->handle($this->body(30)));
        self::assertSame(1, $runs);
        foreach (glob($this->directory . '_f/{,.}*', GLOB_BRACE) ?: [] as $file) {
            is_file($file) && unlink($file);
        }
        @rmdir($this->directory . '_f');
    }

    public function testWithoutADeduplicatorEveryDeliveryRuns(): void
    {
        $runs = 0;
        $router = (new Router())->command('boom', function () use (&$runs): void {
            $runs++;
        });
        $handler = new WebhookHandler(new TelegramClient('t', new TelegramRateLimiter()), $router, new WebhookValidator(null), new NullLogger());

        $handler->handle($this->body(40));
        $handler->handle($this->body(40));

        self::assertSame(2, $runs);
    }

    private function body(int $updateId): string
    {
        return json_encode([
            'update_id' => $updateId,
            'message' => ['message_id' => 1, 'date' => 1, 'chat' => ['id' => 1, 'type' => 'private'], 'text' => '/boom'],
        ], JSON_THROW_ON_ERROR);
    }

    private function handler(callable $commandHandler, ?FailureTracker $tracker = null): WebhookHandler
    {
        return new WebhookHandler(
            new TelegramClient('t', new TelegramRateLimiter()),
            (new Router())->command('boom', $commandHandler),
            new WebhookValidator(null),
            new NullLogger(),
            $tracker,
            new UpdateDeduplicator($this->directory),
        );
    }
}
