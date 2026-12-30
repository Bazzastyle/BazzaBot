<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Unit\Testing;

use Bazzastyle\BazzaBot\Routing\{Context, Router};
use Bazzastyle\BazzaBot\Testing\FakeTelegram;
use Bazzastyle\BazzaBot\Types\{InlineKeyboardButton, InlineKeyboardMarkup, Message};
use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\TestCase;

/** The fake is what bot authors build their own tests on, so it is tested like a public API. */
final class FakeTelegramTest extends TestCase
{
    public function testAHandlerRunsUnchangedAndItsCallsAreRecorded(): void
    {
        $telegram = FakeTelegram::create();
        $router = (new Router())->command('start', static function (Context $c): void {
            $c->client->sendMessage(chat_id: $c->update->getChatId(), text: 'Benvenuto', parse_mode: 'HTML');
        });

        $telegram->dispatch($router, $this->message('/start'));

        $telegram->assertSent('sendMessage', ['chat_id' => 7, 'text' => 'Benvenuto']);
        $telegram->assertSent('sendMessage', times: 1);
        self::assertSame('HTML', $telegram->requests('sendMessage')[0]['params']['parse_mode']);
    }

    public function testTypesObjectsAreComparedStructurally(): void
    {
        $telegram = FakeTelegram::create();
        $telegram->client->sendMessage(
            chat_id: 1,
            text: 'x',
            reply_markup: new InlineKeyboardMarkup([[new InlineKeyboardButton('Ok', callback_data: 'ok')]]),
        );

        $telegram->assertSent('sendMessage', [
            'reply_markup' => ['inline_keyboard' => [[['text' => 'Ok', 'callback_data' => 'ok']]]],
        ]);
    }

    public function testQueuedRepliesComeBackInOrderAndAreTyped(): void
    {
        $telegram = FakeTelegram::create();
        $telegram->reply('sendMessage', ['message_id' => 5, 'date' => 1, 'chat' => ['id' => 1, 'type' => 'private'], 'text' => 'a'])
            ->reply('sendMessage', ['message_id' => 6, 'date' => 1, 'chat' => ['id' => 1, 'type' => 'private'], 'text' => 'b']);

        $first = $telegram->client->sendMessage(chat_id: 1, text: 'a')->resultAs(Message::class);
        $second = $telegram->client->sendMessage(chat_id: 1, text: 'b')->resultAs(Message::class);

        self::assertSame([5, 6], [$first->message_id, $second->message_id]);
        self::assertTrue($telegram->client->sendMessage(chat_id: 1, text: 'c')->ok, 'default answer once the queue is empty');
    }

    public function testFailuresLookLikeTelegramFailures(): void
    {
        $telegram = FakeTelegram::create();
        $telegram->fail('sendMessage', 403, 'Forbidden: bot was blocked by the user');

        $response = $telegram->client->sendMessage(chat_id: 1, text: 'x');

        self::assertFalse($response->ok);
        self::assertTrue($response->isBotBlocked());
    }

    public function testAFailureCanCarryTelegramParameters(): void
    {
        $telegram = FakeTelegram::create();
        $telegram->fail('sendMessage', 400, 'Bad Request: group chat was upgraded to a supergroup chat', ['migrate_to_chat_id' => -1001234567890]);

        $response = $telegram->client->sendMessage(chat_id: 1, text: 'x');

        self::assertSame(400, $response->errorCode);
        self::assertSame(['migrate_to_chat_id' => -1001234567890], $response->parameters);
    }

    public function testResetForgetsTheRecordedRequestsAndTheQueuedAnswers(): void
    {
        $telegram = FakeTelegram::create();
        $telegram->fail('sendMessage', 403, 'Forbidden: bot was blocked by the user');
        $telegram->client->sendMessage(chat_id: 1, text: 'first');
        $telegram->fail('sendMessage', 403, 'Forbidden: bot was blocked by the user');

        $telegram->transport->reset();

        self::assertSame([], $telegram->transport->requests());
        self::assertTrue($telegram->client->sendMessage(chat_id: 1, text: 'again')->ok, 'the queued failure is gone');
    }

    public function testRecipientListenersWorkWithTheFake(): void
    {
        $telegram = FakeTelegram::create();
        $telegram->fail('sendMessage', 403, 'Forbidden: bot was blocked by the user');
        $blocked = [];
        $telegram->client->onRecipientUnreachable(function (int|string $id) use (&$blocked): void {
            $blocked[] = $id;
        });

        $telegram->client->sendMessage(chat_id: 99, text: 'x');

        self::assertSame([99], $blocked);
    }

    public function testNetworkFailureBecomesAFailedResponseAndRetriesCanBeEnabled(): void
    {
        $telegram = FakeTelegram::create();
        $telegram->failNetwork('getMe', 'timeout');
        $response = $telegram->client->getMe();
        self::assertFalse($response->ok);
        self::assertSame('timeout', $response->description);

        $retrying = FakeTelegram::create(maxRetries: 1);
        $retrying->failNetwork('getMe');
        self::assertTrue($retrying->client->getMe()->ok, 'second attempt succeeds');
        self::assertCount(2, $retrying->requests('getMe'));
    }

    public function testBroadcastGoesThroughTheFakeToo(): void
    {
        $telegram = FakeTelegram::create();
        $telegram->fail('sendMessage', 403, 'Forbidden: bot was blocked by the user');

        $results = iterator_to_array($telegram->client->broadcast('sendMessage', [1, 2], ['text' => 'hi']));

        self::assertCount(2, $results);
        self::assertFalse($results['1']->ok);
        self::assertTrue($results['2']->ok);
        $telegram->assertSent('sendMessage', ['chat_id' => 2, 'text' => 'hi'], times: 1);
    }

    public function testAssertSentFailsWithAUsefulMessage(): void
    {
        $telegram = FakeTelegram::create();
        $telegram->client->sendMessage(chat_id: 1, text: 'hello');

        try {
            $telegram->assertSent('sendMessage', ['text' => 'bye']);
            self::fail('should have thrown');
        } catch (ExpectationFailedException $e) {
            self::assertStringContainsString('bye', $e->getMessage());
            self::assertStringContainsString('hello', $e->getMessage(), 'what was actually sent is shown');
        }

        $this->expectException(ExpectationFailedException::class);
        $telegram->assertSent('sendMessage', ['text' => 'hello'], times: 2);
    }

    public function testAssertNothingSent(): void
    {
        $telegram = FakeTelegram::create();
        $telegram->assertNothingSent();

        $telegram->client->getMe();

        $telegram->assertNothingSent('sendMessage');
        $this->expectException(ExpectationFailedException::class);
        $telegram->assertNothingSent();
    }

    public function testCallbackQueriesAndMiddlewareAttributesCanBeTested(): void
    {
        $telegram = FakeTelegram::create();
        $router = new Router();
        $router->callback('ok', static function (Context $c): void {
            $c->client->answerCallbackQuery(callback_query_id: $c->update->getCallbackQueryId(), text: 'Fatto');
        });

        $telegram->dispatch($router, [
            'update_id' => 2,
            'callback_query' => ['id' => 'cb1', 'data' => 'ok', 'from' => ['id' => 7, 'is_bot' => false, 'first_name' => 'A'], 'chat_instance' => 'x'],
        ]);

        $telegram->assertSent('answerCallbackQuery', ['callback_query_id' => 'cb1', 'text' => 'Fatto']);
    }

    public function testNothingLeavesTheProcess(): void
    {
        $telegram = FakeTelegram::create();

        // If this reached the network it would try to resolve fake.invalid and fail; it succeeds instantly.
        self::assertTrue($telegram->client->getMe()->ok);
    }

    /** @return array<string, mixed> */
    private function message(string $text): array
    {
        return [
            'update_id' => 1,
            'message' => ['message_id' => 1, 'date' => 1, 'chat' => ['id' => 7, 'type' => 'private'], 'text' => $text],
        ];
    }

    public function testAFailedAssertionSaysWhatWasExpectedAndWhatWasSent(): void
    {
        $telegram = FakeTelegram::create();
        $telegram->client->sendMessage(chat_id: 1, text: 'hello');

        try {
            $telegram->assertSent('sendMessage', ['text' => 'hello'], times: 2);
            self::fail('should have thrown');
        } catch (ExpectationFailedException $e) {
            self::assertStringContainsString('Expected sendMessage() to be sent 2 time(s) with {"text":"hello"}, but it was sent 1 time(s).', $e->getMessage());
            self::assertStringContainsString('Sent: sendMessage(', $e->getMessage());
        }

        try {
            $telegram->assertSent('sendMessage', ['text' => 'bye']);
            self::fail('should have thrown');
        } catch (ExpectationFailedException $e) {
            self::assertStringContainsString('to be sent with {"text":"bye"}, but it was not sent.', $e->getMessage());
        }

        try {
            FakeTelegram::create()->assertSent('getMe');
            self::fail('should have thrown');
        } catch (ExpectationFailedException $e) {
            self::assertStringContainsString('Sent: nothing', $e->getMessage());
        }
    }

    public function testAssertNothingSentListsWhatWasSent(): void
    {
        $telegram = FakeTelegram::create();
        $telegram->client->getMe();

        try {
            $telegram->assertNothingSent();
            self::fail('should have thrown');
        } catch (ExpectationFailedException $e) {
            self::assertStringContainsString('Expected nothing to be sent, but: getMe(', $e->getMessage());
        }
    }

    public function testRepliesDefaultToTrueAndFailuresKeepTheirCodeAndDescription(): void
    {
        $telegram = FakeTelegram::create();
        $telegram->reply('deleteMessage');
        $telegram->fail('sendMessage', 403, 'Forbidden: bot was blocked by the user');

        self::assertTrue($telegram->client->deleteMessage(chat_id: 1, message_id: 2)->result);

        $failed = $telegram->client->sendMessage(chat_id: 1, text: 'x');
        self::assertSame(403, $failed->errorCode);
        self::assertSame('Forbidden: bot was blocked by the user', $failed->description);
    }

    public function testByDefaultAFailingCallIsNotRetried(): void
    {
        $telegram = FakeTelegram::create();
        $telegram->failNetwork('getMe');

        self::assertFalse($telegram->client->getMe()->ok);
        self::assertCount(1, $telegram->requests('getMe'));
    }

    public function testTheLoggerGivenToContextReachesTheHandler(): void
    {
        $logger = new \Bazzastyle\BazzaBot\Tests\Support\RecordingLogger();

        $context = FakeTelegram::create()->context(['update_id' => 1], $logger);
        $context->logger->info('from the handler');

        self::assertSame(['from the handler'], $logger->messages('info'));
    }
}
