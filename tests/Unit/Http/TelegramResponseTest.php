<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Unit\Http;

use Bazzastyle\BazzaBot\Exception\{HydrationException, TelegramApiException};
use Bazzastyle\BazzaBot\Http\TelegramResponse;
use Bazzastyle\BazzaBot\Types\{Message, User};
use PHPUnit\Framework\TestCase;

final class TelegramResponseTest extends TestCase
{
    public function testParsesOkResponse(): void
    {
        $response = TelegramResponse::fromJson('{"ok":true,"result":{"message_id":1}}');

        self::assertTrue($response->ok);
        self::assertFalse($response->isRateLimited());
        self::assertNull($response->getRetryAfter());
    }

    public function testParsesRateLimitedResponse(): void
    {
        $response = TelegramResponse::fromJson(
            '{"ok":false,"error_code":429,"description":"Too Many Requests","parameters":{"retry_after":5}}',
        );

        self::assertFalse($response->ok);
        self::assertTrue($response->isRateLimited());
        self::assertSame(5, $response->getRetryAfter());
    }

    public function testThrowIfErrorThrowsOnFailure(): void
    {
        $response = TelegramResponse::fromJson('{"ok":false,"error_code":400,"description":"Bad Request"}');

        $this->expectException(TelegramApiException::class);
        $response->throwIfError('sendMessage', ['chat_id' => 1]);
    }

    public function testThrowIfErrorReturnsSelfWhenOk(): void
    {
        $response = TelegramResponse::fromJson('{"ok":true}');

        self::assertSame($response, $response->throwIfError());
    }

    public function testMalformedJsonYieldsNotOk(): void
    {
        $response = TelegramResponse::fromJson('not json');

        self::assertFalse($response->ok);
    }

    public function testResultAsReturnsATypedObject(): void
    {
        $response = TelegramResponse::fromJson(
            '{"ok":true,"result":{"message_id":9,"date":1,"chat":{"id":5,"type":"private"},"text":"hi"}}',
        );

        $message = $response->resultAs(Message::class);

        self::assertSame(9, $message->message_id);
        self::assertSame(5, $message->chat->id);
        self::assertSame('hi', $message->text);
    }

    public function testResultListAsReturnsTypedObjects(): void
    {
        $response = TelegramResponse::fromJson(
            '{"ok":true,"result":[{"id":1,"is_bot":false,"first_name":"A"},{"id":2,"is_bot":false,"first_name":"B"}]}',
        );

        $users = $response->resultListAs(User::class);

        self::assertCount(2, $users);
        self::assertSame('B', $users[1]->first_name);
    }

    public function testTypedResultOfAFailedResponseThrows(): void
    {
        $response = TelegramResponse::fromJson('{"ok":false,"error_code":400,"description":"Bad Request"}');

        $this->expectException(HydrationException::class);
        $this->expectExceptionMessage('[400] Bad Request');
        $response->resultAs(Message::class);
    }

    public function testTypedResultWithTheWrongShapeThrows(): void
    {
        $this->expectException(HydrationException::class);
        TelegramResponse::fromJson('{"ok":true,"result":true}')->resultAs(Message::class);
    }

    public function testResultListAsRejectsANonList(): void
    {
        $this->expectException(HydrationException::class);
        TelegramResponse::fromJson('{"ok":true,"result":{"id":1}}')->resultListAs(User::class);
    }

    public function testAFailureWithoutCodeOrDescriptionIsReportedAsZeroAndUnknown(): void
    {
        $response = TelegramResponse::fromJson('{"ok":false}');

        try {
            $response->throwIfError('sendMessage');
            self::fail('TelegramApiException expected');
        } catch (TelegramApiException $e) {
            self::assertSame('Telegram API error on "sendMessage": [0] unknown error', $e->getMessage());
            self::assertSame(0, $e->getCode());
        }

        try {
            $response->resultAs(Message::class);
            self::fail('HydrationException expected');
        } catch (HydrationException $e) {
            self::assertSame('Cannot read the result of a failed response: [0] unknown error', $e->getMessage());
        }
    }

    public function testTheMethodNameIsOptionalWhenThrowing(): void
    {
        $this->expectException(TelegramApiException::class);
        $this->expectExceptionMessage('Telegram API error on "": [400] Bad Request');

        TelegramResponse::fromJson('{"ok":false,"error_code":400,"description":"Bad Request"}')->throwIfError();
    }
}
