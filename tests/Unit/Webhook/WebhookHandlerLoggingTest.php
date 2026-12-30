<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Unit\Webhook;

use Bazzastyle\BazzaBot\Http\TelegramClient;
use Bazzastyle\BazzaBot\RateLimit\TelegramRateLimiter;
use Bazzastyle\BazzaBot\Routing\Router;
use Bazzastyle\BazzaBot\Tests\Support\RecordingLogger;
use Bazzastyle\BazzaBot\Webhook\{FailureTracker, UpdateDeduplicator, WebhookHandler, WebhookValidator};
use PHPUnit\Framework\TestCase;

/** What the webhook handler logs and records, update by update: the evidence an operator has when something fails. */
final class WebhookHandlerLoggingTest extends TestCase
{
    private string $directory;

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/tgfw_whlog_' . uniqid('', true);
        $this->logger = new RecordingLogger();
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '*/{,.}*', GLOB_BRACE) ?: [] as $file) {
            is_file($file) && unlink($file);
        }
        foreach (glob($this->directory . '*', GLOB_ONLYDIR) ?: [] as $dir) {
            @rmdir($dir);
        }
    }

    public function testAWrongSecretIsLoggedAsAValidationFailure(): void
    {
        $handler = $this->handler(static function (): void {
        }, secret: 'right');

        self::assertSame(401, $handler->handle($this->body(1), 'wrong'));
        self::assertSame(['Webhook validation failed: Invalid or missing X-Telegram-Bot-Api-Secret-Token header'], $this->logger->messages('warning'));
    }

    public function testTheSourceIpAllowlistIsAppliedWhenEnforced(): void
    {
        $handler = $this->handler(static function (): void {
        }, enforceIp: true);

        self::assertSame(401, $handler->handle($this->body(1), null, '203.0.113.9'));
        self::assertSame(200, $handler->handle($this->body(1), null, '149.154.167.50'));
        self::assertSame(['Webhook validation failed: Source IP 203.0.113.9 is not in the Telegram allowlist'], $this->logger->messages('warning'));
    }

    public function testAnEmptyBodyIsLoggedWithItsReason(): void
    {
        $handler = $this->handler(static function (): void {
        });

        self::assertSame(400, $handler->handle(''));
        self::assertSame(['Invalid update payload: Empty request body'], $this->logger->messages('warning'));
    }

    public function testAMalformedBodyIsLoggedAsAnInvalidPayload(): void
    {
        $handler = $this->handler(static function (): void {
        });

        self::assertSame(400, $handler->handle('{not json'));
        $warnings = $this->logger->messages('warning');
        self::assertCount(1, $warnings);
        self::assertStringStartsWith('Invalid update payload: ', $warnings[0]);
        self::assertNotSame('Invalid update payload: ', $warnings[0], 'the reason is included');
    }

    public function testADuplicateIsLoggedWithItsUpdateId(): void
    {
        $handler = $this->handler(static function (): void {
        }, dedup: new UpdateDeduplicator($this->directory . '_d'));

        $handler->handle($this->body(55));
        $handler->handle($this->body(55));

        $infos = array_values(array_filter($this->logger->records, static fn (array $r): bool => $r['level'] === 'info'));
        self::assertCount(1, $infos);
        self::assertSame('Duplicate update ignored', $infos[0]['message']);
        self::assertSame(['update_id' => 55], $infos[0]['context']);
    }

    public function testSuccessMarksTheUpdateDoneAndForgetsItsFailures(): void
    {
        $runs = 0;
        $tracker = new FailureTracker($this->directory . '_f', 5);
        // A negative timeout makes a bare claim expire at once: only "done" can block the next delivery.
        $dedup = new UpdateDeduplicator($this->directory . '_d', 21600, -1);
        $handler = $this->handler(function () use (&$runs, $tracker): void {
            $runs++;
            if ($runs === 1) {
                throw new \RuntimeException('first time');
            }
        }, $tracker, dedup: $dedup);

        self::assertSame(500, $handler->handle($this->body(7)));
        self::assertSame(1, $tracker->failures(7));
        self::assertSame(200, $handler->handle($this->body(7)));
        self::assertSame(0, $tracker->failures(7), 'a success clears the counter');
        self::assertSame(200, $handler->handle($this->body(7)));
        self::assertSame(2, $runs, 'and marks the update as done');
    }

    public function testAFailureWithinTheBudgetIsLoggedWithTheAttemptAndReleasesTheClaim(): void
    {
        $runs = 0;
        $tracker = new FailureTracker($this->directory . '_f', 3);
        $handler = $this->handler(function () use (&$runs): void {
            $runs++;
            throw new \RuntimeException('transient');
        }, $tracker, dedup: new UpdateDeduplicator($this->directory . '_d'));

        self::assertSame(500, $handler->handle($this->body(8)));
        self::assertSame(500, $handler->handle($this->body(8)));
        self::assertSame(2, $runs, 'the claim was released, so the redelivery runs');

        $critical = array_values(array_filter($this->logger->records, static fn (array $r): bool => $r['level'] === 'critical'));
        self::assertSame('Unhandled exception in webhook, Telegram will retry: transient', $critical[1]['message']);
        self::assertSame('transient', $critical[1]['context']['message']);
        self::assertSame(8, $critical[1]['context']['update_id']);
        self::assertInstanceOf(\RuntimeException::class, $critical[1]['context']['exception']);
        self::assertSame(2, $critical[1]['context']['attempt']);
        self::assertSame(3, $critical[1]['context']['max_retries']);
    }

    public function testAnUpdateThatSpentItsBudgetIsDroppedAndNotRunAgain(): void
    {
        $runs = 0;
        $handler = $this->handler(function () use (&$runs): void {
            $runs++;
            throw new \RuntimeException('always');
        }, new FailureTracker($this->directory . '_f', 1), dedup: new UpdateDeduplicator($this->directory . '_d', 21600, -1));

        self::assertSame(500, $handler->handle($this->body(9)));
        self::assertSame(200, $handler->handle($this->body(9)), 'budget spent: dropped and acknowledged');
        self::assertSame(200, $handler->handle($this->body(9)));
        self::assertSame(2, $runs, 'a dropped update is marked done');
        self::assertContains('Update dropped after failing its retry budget: always', $this->logger->messages('critical'));
    }

    public function testAFailureWithoutATrackerIsLoggedWithItsContextAndReleasesTheClaim(): void
    {
        $handler = $this->handler(static function (): void {
            throw new \LogicException('kaput');
        }, dedup: new UpdateDeduplicator($this->directory . '_d'));

        self::assertSame(500, $handler->handle($this->body(12)));
        self::assertSame(500, $handler->handle($this->body(12)), 'released: not mistaken for a duplicate');

        $critical = $this->logger->records[0];
        self::assertSame('critical', $critical['level']);
        self::assertSame('Unhandled exception in webhook: kaput', $critical['message']);
        self::assertSame(12, $critical['context']['update_id']);
        self::assertInstanceOf(\LogicException::class, $critical['context']['exception']);
    }

    private function body(int $updateId): string
    {
        return json_encode([
            'update_id' => $updateId,
            'message' => ['message_id' => 1, 'date' => 1, 'chat' => ['id' => 1, 'type' => 'private'], 'text' => '/boom'],
        ], JSON_THROW_ON_ERROR);
    }

    private function handler(callable $commandHandler, ?FailureTracker $tracker = null, ?UpdateDeduplicator $dedup = null, ?string $secret = null, bool $enforceIp = false): WebhookHandler
    {
        return new WebhookHandler(
            new TelegramClient('token', new TelegramRateLimiter()),
            (new Router())->command('boom', $commandHandler),
            new WebhookValidator($secret, $enforceIp),
            $this->logger,
            $tracker,
            $dedup,
        );
    }
}
