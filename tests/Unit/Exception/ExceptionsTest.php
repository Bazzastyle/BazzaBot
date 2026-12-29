<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Unit\Exception;

use Bazzastyle\BazzaBot\Exception\{DatabaseException, TelegramApiException};
use Bazzastyle\BazzaBot\Http\TelegramResponse;
use PHPUnit\Framework\TestCase;

final class ExceptionsTest extends TestCase
{
    public function testTelegramApiExceptionExposesContext(): void
    {
        $response = new TelegramResponse(false, null, 400, 'Bad Request: chat not found');
        $e = new TelegramApiException($response, 'sendMessage', ['chat_id' => 1]);

        self::assertSame('Telegram API error on "sendMessage": [400] Bad Request: chat not found', $e->getMessage());
        self::assertSame(400, $e->getCode());
        self::assertSame($response, $e->getResponse());
        self::assertSame('sendMessage', $e->getMethod());
        self::assertSame(['chat_id' => 1], $e->getParams());
    }

    public function testTelegramApiExceptionDefaultsWhenResponseHasNoDetails(): void
    {
        $e = new TelegramApiException(new TelegramResponse(false), 'getMe');

        self::assertStringContainsString('[0] unknown error', $e->getMessage());
        self::assertSame([], $e->getParams());
    }

    public function testDatabaseExceptionWrapsPdoExceptionWithoutValues(): void
    {
        $pdo = new \PDOException('boom', 42);
        $e = DatabaseException::fromPdoException($pdo, 'SELECT 1');

        self::assertSame('Database query failed (SELECT 1): boom', $e->getMessage());
        self::assertSame(42, $e->getCode());
        self::assertSame($pdo, $e->getPrevious());
    }
}
