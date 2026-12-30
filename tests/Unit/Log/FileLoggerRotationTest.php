<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Unit\Log;

use Bazzastyle\BazzaBot\Log\FileLogger;
use PHPUnit\Framework\TestCase;

final class FileLoggerRotationTest extends TestCase
{
    private string $directory;
    private int $now;
    private string $previousTimezone;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/tgfw_log_' . uniqid('', true);
        mkdir($this->directory);
        $this->previousTimezone = date_default_timezone_get();
        date_default_timezone_set('Europe/Rome');
        $this->now = (int) strtotime('2026-12-29 10:00:00');
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->previousTimezone);
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
    }

    public function testLinesGoToTheFileOfTheCurrentDay(): void
    {
        $logger = $this->logger(7);

        $logger->info('hello');

        self::assertFileExists($this->directory . '/bot-2026-12-29.log');
        self::assertFileDoesNotExist($this->directory . '/bot.log');
        self::assertStringContainsString('bot.INFO: hello', (string) file_get_contents($this->directory . '/bot-2026-12-29.log'));
        self::assertSame($this->directory . '/bot-2026-12-29.log', $logger->currentFilePath());
    }

    public function testPlaceholdersAreReplacedWithTheContextValues(): void
    {
        $logger = $this->logger(7);

        $logger->info('Hello {name}, update #{id} is {ok}', ['name' => 'Mario', 'id' => 42, 'ok' => true]);

        $line = (string) file_get_contents($this->directory . '/bot-2026-12-29.log');
        self::assertStringContainsString('bot.INFO: Hello Mario, update #42 is 1', $line);
        self::assertStringNotContainsString('{name}', $line);
    }

    public function testTheNextDayStartsANewFile(): void
    {
        $logger = $this->logger(7);
        $logger->info('today');

        $this->now = (int) strtotime('2026-12-30 00:00:05');
        $logger->info('tomorrow');

        self::assertStringNotContainsString('tomorrow', (string) file_get_contents($this->directory . '/bot-2026-12-29.log'));
        self::assertStringContainsString('tomorrow', (string) file_get_contents($this->directory . '/bot-2026-12-30.log'));
    }

    public function testFilesOlderThanTheRetentionAreDeletedAndTheRestKept(): void
    {
        foreach (['2026-12-20', '2026-12-21', '2026-12-22', '2026-12-23', '2026-12-28'] as $day) {
            touch($this->directory . "/bot-{$day}.log");
        }

        $this->logger(7)->info('x');   // 7 days: 12-23 .. 12-29

        self::assertFileDoesNotExist($this->directory . '/bot-2026-12-20.log');
        self::assertFileDoesNotExist($this->directory . '/bot-2026-12-21.log');
        self::assertFileDoesNotExist($this->directory . '/bot-2026-12-22.log');
        self::assertFileExists($this->directory . '/bot-2026-12-23.log', 'the oldest day still inside the window');
        self::assertFileExists($this->directory . '/bot-2026-12-28.log');
        self::assertFileExists($this->directory . '/bot-2026-12-29.log');
    }

    public function testRetentionOfOneKeepsOnlyToday(): void
    {
        touch($this->directory . '/bot-2026-12-28.log');

        $this->logger(1)->info('x');

        self::assertFileDoesNotExist($this->directory . '/bot-2026-12-28.log');
        self::assertFileExists($this->directory . '/bot-2026-12-29.log');
    }

    public function testRetentionCrossesMonthAndYearBoundaries(): void
    {
        $this->now = (int) strtotime('2027-01-03 12:00:00');
        touch($this->directory . '/bot-2026-12-27.log');
        touch($this->directory . '/bot-2026-12-28.log');

        $this->logger(7)->info('x');   // 12-28 .. 01-03

        self::assertFileDoesNotExist($this->directory . '/bot-2026-12-27.log');
        self::assertFileExists($this->directory . '/bot-2026-12-28.log');
    }

    public function testOnlyMatchingFilesAreEverDeleted(): void
    {
        $untouchable = ['bot.log', 'bot-2020-01-01.txt', 'other-2020-01-01.log', 'bot-latest.log', 'bot-2020-1-1.log', 'rate_limit_abc.json'];
        foreach ($untouchable as $file) {
            touch($this->directory . '/' . $file, 1);
        }
        touch($this->directory . '/bot-2020-01-01.log', 1);

        $this->logger(7)->info('x');

        self::assertFileDoesNotExist($this->directory . '/bot-2020-01-01.log');
        foreach ($untouchable as $file) {
            self::assertFileExists($this->directory . '/' . $file, $file . ' must be left alone');
        }
    }

    public function testRetentionZeroKeepsTheSingleFileAndDeletesNothing(): void
    {
        touch($this->directory . '/bot-2020-01-01.log');

        $logger = $this->logger(0);
        $logger->info('x');

        self::assertFileExists($this->directory . '/bot.log');
        self::assertFileExists($this->directory . '/bot-2020-01-01.log');
        self::assertSame($this->directory . '/bot.log', $logger->currentFilePath());
    }

    public function testFilesWithoutExtensionAreRotatedToo(): void
    {
        $logger = new FileLogger($this->directory . '/botlog', 'bot', 'debug', 3, fn (): int => $this->now);
        touch($this->directory . '/botlog-2026-12-01');

        $logger->info('x');

        self::assertFileExists($this->directory . '/botlog-2026-12-29');
        self::assertFileDoesNotExist($this->directory . '/botlog-2026-12-01');
    }

    public function testPruningHappensOnlyWhenADayFileIsCreated(): void
    {
        $logger = $this->logger(7);
        $logger->info('first');
        touch($this->directory . '/bot-2020-01-01.log');

        $logger->info('second');   // today's file already exists: no scan

        self::assertFileExists($this->directory . '/bot-2020-01-01.log');
    }

    public function testConcurrentProcessesWriteTheSameDayFileWithoutLosingLines(): void
    {
        $script = sprintf(
            'require %s; $l = new Bazzastyle\BazzaBot\Log\FileLogger(%s, "bot", "debug", 7); for ($i = 0; $i < 200; $i++) { $l->info("p" . $argv[1] . "-" . $i); }',
            var_export(__DIR__ . '/../../../vendor/autoload.php', true),
            var_export($this->directory . '/bot.log', true),
        );
        $processes = [];
        $pipes = [];
        for ($p = 0; $p < 4; $p++) {
            $processes[$p] = proc_open([\Bazzastyle\BazzaBot\Tests\Support\PhpBinary::path(), '-r', $script, (string) $p], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$p]);
        }
        foreach ($processes as $p => $process) {
            stream_get_contents($pipes[$p][1]);
            proc_close($process);
        }

        $files = glob($this->directory . '/bot-*.log') ?: [];
        self::assertCount(1, $files);
        $lines = file($files[0], FILE_IGNORE_NEW_LINES) ?: [];
        self::assertCount(800, $lines, 'every line of every process is there, none is torn');
    }

    private function logger(int $retention): FileLogger
    {
        return new FileLogger($this->directory . '/bot.log', 'bot', 'debug', $retention, fn (): int => $this->now);
    }
}
