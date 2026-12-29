<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Unit\Http;

use Bazzastyle\BazzaBot\Http\TelegramResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Classification helpers of TelegramResponse. */
final class TelegramResponseErrorTest extends TestCase
{
    /**
     * @return iterable<string, array{int, string, bool, bool, bool}> code, description, blocked, unavailable, unreachable
     */
    public static function errors(): iterable
    {
        yield 'blocked' => [403, 'Forbidden: bot was blocked by the user', true, false, true];
        yield 'deactivated' => [403, 'Forbidden: user is deactivated', false, true, true];
        yield 'kicked' => [403, 'Forbidden: bot was kicked from the supergroup chat', false, true, true];
        yield 'not a member' => [403, 'Forbidden: bot is not a member of the channel chat', false, true, true];
        yield 'chat not found' => [400, 'Bad Request: chat not found', false, true, true];
        yield 'case insensitive' => [403, 'FORBIDDEN: BOT WAS BLOCKED BY THE USER', true, false, true];
        yield 'too long' => [400, 'Bad Request: message is too long', false, false, false];
        yield 'wrong code' => [400, 'bot was blocked by the user', false, false, false];
        yield 'other 403' => [403, 'Forbidden: not enough rights to send text messages', false, false, false];
    }

    #[DataProvider('errors')]
    public function testClassification(int $code, string $description, bool $blocked, bool $unavailable, bool $unreachable): void
    {
        $r = new TelegramResponse(false, null, $code, $description);

        self::assertSame($blocked, $r->isBotBlocked());
        self::assertSame($unavailable, $r->isChatUnavailable());
        self::assertSame($unreachable, $r->isRecipientUnreachable());
    }

    public function testServerErrorRange(): void
    {
        self::assertTrue((new TelegramResponse(false, null, 500))->isServerError());
        self::assertTrue((new TelegramResponse(false, null, 599))->isServerError());
        self::assertFalse((new TelegramResponse(false, null, 499))->isServerError());
        self::assertFalse((new TelegramResponse(false, null, 600))->isServerError());
        self::assertFalse((new TelegramResponse(true))->isServerError());
    }

    public function testMigrateToChatId(): void
    {
        $r = TelegramResponse::fromJson('{"ok":false,"error_code":400,"description":"x","parameters":{"migrate_to_chat_id":-1001234567890}}');

        self::assertSame(-1001234567890, $r->getMigrateToChatId());
        self::assertNull((new TelegramResponse(true))->getMigrateToChatId());
        self::assertNull((new TelegramResponse(false, null, 400, 'x', ['migrate_to_chat_id' => 'abc']))->getMigrateToChatId());
    }
}
