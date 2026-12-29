<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Unit\Polling;

use Bazzastyle\BazzaBot\Http\TelegramClient;
use Bazzastyle\BazzaBot\Polling\PollingRunner;
use Bazzastyle\BazzaBot\RateLimit\TelegramRateLimiter;
use Bazzastyle\BazzaBot\Routing\{Context, Router};
use Bazzastyle\BazzaBot\Tests\Support\{FakeTelegramServer, PhpBinary, RecordingLogger};
use PHPUnit\Framework\TestCase;

/**
 * Runs the real polling loop (client, router, offset file) against the fake Telegram server.
 * Every test ends the loop from inside a handler, which is how a bot is stopped from the outside too.
 */
final class PollingRunnerTest extends TestCase
{
    private static FakeTelegramServer $server;

    private string $workDir;
    private string $offsetFile;
    private RecordingLogger $logger;

    public static function setUpBeforeClass(): void
    {
        self::$server = FakeTelegramServer::start();
    }

    public static function tearDownAfterClass(): void
    {
        self::$server->waitIdle();
        self::$server->stop();
    }

    protected function setUp(): void
    {
        self::$server->waitIdle();
        self::$server->reset();
        $this->workDir = sys_get_temp_dir() . '/tgfw_poll_' . uniqid('', true);
        mkdir($this->workDir, 0775, true);
        $this->offsetFile = $this->workDir . '/state/polling.offset';
        $this->logger = new RecordingLogger();
    }

    protected function tearDown(): void
    {
        foreach (glob($this->workDir . '/{state/,}*', GLOB_BRACE) ?: [] as $file) {
            is_file($file) ? unlink($file) : @rmdir($file);
        }
        @rmdir($this->workDir . '/state');
        @rmdir($this->workDir);
    }

    public function testUpdatesAreHandledInOrderAndTheOffsetPointsPastTheLastOne(): void
    {
        self::$server->enqueueOk('getUpdates', [$this->update(10, 'a'), $this->update(11, 'b')]);

        $handled = [];
        $runner = $this->runner(function (Context $c) use (&$handled, &$runner): void {
            $handled[] = $c->update->updateId;
            if (count($handled) === 2) {
                $runner->stop();
            }
        });

        $runner->run();

        self::assertSame([10, 11], $handled);
        self::assertSame('12', file_get_contents($this->offsetFile));
        self::assertCount(1, self::$server->requests('getUpdates'), 'the loop ends after the batch in which stop() was called');
    }

    public function testTheFirstRequestStartsFromTheStoredOffset(): void
    {
        mkdir(dirname($this->offsetFile), 0775, true);
        file_put_contents($this->offsetFile, '12');
        self::$server->enqueueOk('getUpdates', [$this->update(12, 'x')]);

        $runner = $this->runner(function (Context $c) use (&$runner): void {
            $runner->stop();
        });
        $runner->run();

        self::assertSame('12', self::$server->requests('getUpdates')[0]['post']['offset']);
        self::assertSame('13', file_get_contents($this->offsetFile));
    }

    public function testACorruptOffsetFileRestartsFromZero(): void
    {
        mkdir(dirname($this->offsetFile), 0775, true);
        file_put_contents($this->offsetFile, 'garbage');
        self::$server->enqueueOk('getUpdates', [$this->update(1, 'x')]);

        $runner = $this->runner(function (Context $c) use (&$runner): void {
            $runner->stop();
        });
        $runner->run();

        self::assertSame('0', self::$server->requests('getUpdates')[0]['post']['offset']);
    }

    public function testAHandlerExceptionIsLoggedAndDoesNotStopTheLoopNorLoseTheOffset(): void
    {
        self::$server->enqueueOk('getUpdates', [$this->update(20, 'boom'), $this->update(21, 'fine')]);

        $handled = [];
        $runner = $this->runner(function (Context $c) use (&$handled, &$runner): void {
            $handled[] = $c->update->updateId;
            if ($c->update->getText() === 'boom') {
                throw new \RuntimeException('handler bug');
            }
            $runner->stop();
        });
        $runner->run();

        self::assertSame([20, 21], $handled, 'the update after the failing one is still processed');
        self::assertSame('22', file_get_contents($this->offsetFile), 'the failed update is skipped, not retried forever');
        $errors = $this->logger->messages('error');
        self::assertCount(1, $errors);
        self::assertStringContainsString('update 20', $errors[0]);
        self::assertStringContainsString('handler bug', $errors[0]);
    }

    public function testAFailedGetUpdatesIsLoggedAndRetried(): void
    {
        self::$server->enqueueError('getUpdates', 502, 'Bad Gateway');
        self::$server->enqueueOk('getUpdates', [$this->update(30, 'x')]);

        $runner = $this->runner(function (Context $c) use (&$runner): void {
            $runner->stop();
        });
        $runner->run();

        self::assertCount(2, self::$server->requests('getUpdates'));
        self::assertContains('getUpdates failed: Bad Gateway', $this->logger->messages('error'));
        self::assertSame('31', file_get_contents($this->offsetFile));
    }

    public function testEntriesThatAreNotObjectsAreIgnored(): void
    {
        self::$server->enqueueOk('getUpdates', [5, null, 'junk', $this->update(40, 'x')]);

        $handled = [];
        $runner = $this->runner(function (Context $c) use (&$handled, &$runner): void {
            $handled[] = $c->update->updateId;
            $runner->stop();
        });
        $runner->run();

        self::assertSame([40], $handled);
    }

    public function testLimitTimeoutAndAllowedUpdatesAreSentToTelegram(): void
    {
        self::$server->enqueueOk('getUpdates', [$this->update(50, 'x')]);

        $runner = $this->runner(function (Context $c) use (&$runner): void {
            $runner->stop();
        }, limit: 25, timeout: 3, allowedUpdates: ['message', 'callback_query']);
        $runner->run();

        $post = self::$server->requests('getUpdates')[0]['post'];
        self::assertSame('25', $post['limit']);
        self::assertSame('3', $post['timeout']);
        self::assertSame(['message', 'callback_query'], json_decode($post['allowed_updates'], true));
    }

    public function testStopBeforeRunDoesNotPoll(): void
    {
        $runner = $this->runner(static function (Context $c): void {
        });
        $runner->stop();
        $runner->run();

        self::assertSame([], self::$server->requests('getUpdates'));
    }

    public function testAnIdleLongPollEndsWithoutErrors(): void
    {
        // An empty answer after a long poll is the normal idle case: no error, no offset written.
        self::$server->enqueueOk('getUpdates', [], delayMs: 200);
        self::$server->enqueueOk('getUpdates', [$this->update(60, 'x')]);

        $runner = $this->runner(function (Context $c) use (&$runner): void {
            $runner->stop();
        });
        $runner->run();

        self::assertSame([], $this->logger->messages('error'));
        self::assertCount(2, self::$server->requests('getUpdates'));
        self::assertSame('0', self::$server->requests('getUpdates')[1]['post']['offset'], 'the offset does not move while idle');
    }

    public function testSigtermEndsTheLoopCleanly(): void
    {
        if (!function_exists('pcntl_signal') || !function_exists('proc_open')) {
            self::markTestSkipped('pcntl and proc_open are required.');
        }

        // The server holds getUpdates for 1.2 s, like an idle long poll. SIGTERM arrives meanwhile.
        self::$server->enqueueOk('getUpdates', [], delayMs: 1200);

        $script = sprintf(
            'require %s; '
            . '$l = new Bazzastyle\BazzaBot\Tests\Support\RecordingLogger(); '
            . '$c = new Bazzastyle\BazzaBot\Http\TelegramClient("t", new Bazzastyle\BazzaBot\RateLimit\TelegramRateLimiter(), $l, %s, 10, 2, 0); '
            . '$r = new Bazzastyle\BazzaBot\Polling\PollingRunner($c, new Bazzastyle\BazzaBot\Routing\Router(), $l, %s, 100, 1); '
            . 'echo "started\n"; $r->run(); echo "stopped\n";',
            var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true),
            var_export(self::$server->baseUrl, true),
            var_export($this->offsetFile, true),
        );

        $process = proc_open([PhpBinary::path(), '-r', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);

        // Wait until the loop is really polling, then ask it to stop.
        $deadline = microtime(true) + 5;
        while (self::$server->requests('getUpdates') === [] && microtime(true) < $deadline) {
            usleep(20_000);
        }
        self::assertNotSame([], self::$server->requests('getUpdates'), 'the child never started polling');

        proc_terminate($process, SIGTERM);

        stream_set_blocking($pipes[1], true);
        $output = stream_get_contents($pipes[1]);
        $exit = proc_close($process);

        self::assertStringContainsString('stopped', $output, 'run() must return on SIGTERM instead of the process being killed');
        self::assertSame(0, $exit);
    }

    /**
     * Builds a runner whose router passes every message to the given handler.
     *
     * @param array<int, string>|null $allowedUpdates
     */
    private function runner(callable $handler, int $limit = 100, int $timeout = 1, ?array $allowedUpdates = null): PollingRunner
    {
        $router = (new Router())->onUpdateType(\Bazzastyle\BazzaBot\Update\UpdateType::Message, $handler);

        return new PollingRunner(
            new TelegramClient('tok', new TelegramRateLimiter(), $this->logger, self::$server->baseUrl, 10, 2, 0),
            $router,
            $this->logger,
            $this->offsetFile,
            $limit,
            $timeout,
            $allowedUpdates,
        );
    }

    /** @return array<string, mixed> */
    private function update(int $id, string $text): array
    {
        return [
            'update_id' => $id,
            'message' => ['message_id' => $id, 'date' => 1, 'chat' => ['id' => 1, 'type' => 'private'], 'text' => $text],
        ];
    }
}
