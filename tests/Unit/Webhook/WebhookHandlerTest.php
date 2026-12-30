<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Unit\Webhook;

use Bazzastyle\BazzaBot\Exception\InvalidUpdateException;
use Bazzastyle\BazzaBot\Http\TelegramClient;
use Bazzastyle\BazzaBot\RateLimit\TelegramRateLimiter;
use Bazzastyle\BazzaBot\Routing\{Context, Router};
use Bazzastyle\BazzaBot\Webhook\{FailureTracker, WebhookHandler, WebhookValidator};
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

final class WebhookHandlerTest extends TestCase
{
    private string $directory;

    /** @var array<int, array{0: string, 1: string}> */
    private array $logs = [];

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/tgfw_wh_' . uniqid('', true);
        $this->logs = [];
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

    public function testSuccessfulUpdateAnswers200(): void
    {
        $handler = $this->handler(static function (Context $c): void {
        });

        self::assertSame(200, $handler->handle($this->body(1)));
    }

    public function testWithoutTrackerEveryHandlerFailureAnswers500(): void
    {
        $handler = $this->handler(static function (Context $c): void {
            throw new \RuntimeException('boom');
        });

        self::assertSame(500, $handler->handle($this->body(1)));
        self::assertSame(500, $handler->handle($this->body(1)));
        self::assertSame(500, $handler->handle($this->body(1)));
    }

    public function testFailingUpdateIsRetriedWithinItsBudgetThenAcknowledged(): void
    {
        $tracker = new FailureTracker($this->directory, 2);
        $handler = $this->handler(static function (Context $c): void {
            throw new \RuntimeException('boom');
        }, $tracker);

        self::assertSame(500, $handler->handle($this->body(7)));
        self::assertSame(500, $handler->handle($this->body(7)));
        self::assertSame(200, $handler->handle($this->body(7)), 'budget spent: acknowledge so it is not redelivered');

        $levels = array_column($this->logs, 0);
        self::assertSame(['critical', 'critical', 'critical'], $levels);
        self::assertStringContainsString('dropped', $this->logs[2][1]);
        self::assertStringContainsString('will retry', $this->logs[0][1]);
    }

    public function testZeroRetriesAcknowledgesTheFirstFailure(): void
    {
        $handler = $this->handler(static function (Context $c): void {
            throw new \RuntimeException('boom');
        }, new FailureTracker($this->directory, 0));

        self::assertSame(200, $handler->handle($this->body(3)));
        self::assertStringContainsString('dropped', $this->logs[0][1]);
    }

    public function testSuccessAfterAFailureClearsTheCounter(): void
    {
        $tracker = new FailureTracker($this->directory, 3);
        $fail = true;
        $handler = $this->handler(static function (Context $c) use (&$fail): void {
            if ($fail) {
                throw new \RuntimeException('transient');
            }
        }, $tracker);

        self::assertSame(500, $handler->handle($this->body(4)));
        self::assertSame(1, $tracker->failures(4));

        $fail = false;
        self::assertSame(200, $handler->handle($this->body(4)));
        self::assertSame(0, $tracker->failures(4));
    }

    public function testInvalidPayloadAnswers400AndIsNeverTracked(): void
    {
        $tracker = new FailureTracker($this->directory, 3);
        $handler = $this->handler(static function (Context $c): void {
        }, $tracker);

        self::assertSame(400, $handler->handle('not json'));
        self::assertSame(400, $handler->handle('{"no_update_id":1}'));
    }

    public function testWrongSecretAnswers401(): void
    {
        $handler = $this->handler(static function (Context $c): void {
        }, null, 'expected-secret');

        self::assertSame(401, $handler->handle($this->body(1), 'wrong'));
        self::assertSame(200, $handler->handle($this->body(1), 'expected-secret'));
    }

    public function testInvalidUpdateExceptionFromAHandlerIsAHandlerFailureNotABadRequest(): void
    {
        $handler = $this->handler(static function (Context $c): void {
            throw new InvalidUpdateException('raised by application code');
        }, new FailureTracker($this->directory, 1));

        self::assertSame(500, $handler->handle($this->body(6)));
    }

    public function testAnEmptyBodyIsABadRequestAndIsNotCountedAsAHandlerFailure(): void
    {
        $handler = $this->handler(static function (Context $c): void {
            throw new \LogicException('never reached');
        }, new FailureTracker($this->directory, 1));

        self::assertSame(400, $handler->handle(''));
    }

    private function body(int $updateId): string
    {
        return json_encode([
            'update_id' => $updateId,
            'message' => ['message_id' => 1, 'date' => 1, 'chat' => ['id' => 1, 'type' => 'private'], 'text' => '/boom'],
        ], JSON_THROW_ON_ERROR);
    }

    private function handler(callable $commandHandler, ?FailureTracker $tracker = null, ?string $secret = null): WebhookHandler
    {
        $router = (new Router())->command('boom', $commandHandler);
        $logger = new class ($this->logs) extends AbstractLogger {
            /** @param array<int, array{0: string, 1: string}> $logs */
            public function __construct(private array &$logs)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->logs[] = [(string) $level, strtr((string) $message, ['{message}' => (string) ($context['message'] ?? '')])];
            }
        };

        return new WebhookHandler(
            new TelegramClient('token', new TelegramRateLimiter()),
            $router,
            new WebhookValidator($secret),
            $logger,
            $tracker,
        );
    }
}
