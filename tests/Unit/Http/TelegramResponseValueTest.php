<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Unit\Http;

use Bazzastyle\BazzaBot\Exception\{HydrationException, TelegramApiException};
use Bazzastyle\BazzaBot\Http\TelegramResponse;
use Bazzastyle\BazzaBot\Testing\FakeTelegram;
use Bazzastyle\BazzaBot\Types\{ChatMemberAdministrator, ChatMemberOwner, Message, MessageEntity, Update, User};
use PHPUnit\Framework\TestCase;

/** value(): the result of a generated method, already typed. */
final class TelegramResponseValueTest extends TestCase
{
    private const MESSAGE = [
        'message_id' => 5, 'date' => 1, 'chat' => ['id' => 7, 'type' => 'private'], 'text' => 'hi',
        'entities' => [['type' => 'bold', 'offset' => 0, 'length' => 2]],
    ];

    public function testSendMessageGivesAMessageWithTypedEntities(): void
    {
        $telegram = FakeTelegram::create()->reply('sendMessage', self::MESSAGE);

        $message = $telegram->client->sendMessage(chat_id: 7, text: 'hi')->value();

        self::assertInstanceOf(Message::class, $message);
        self::assertSame(5, $message->message_id);
        self::assertContainsOnlyInstancesOf(MessageEntity::class, $message->entities);
    }

    public function testListsOfAbstractTypesComeBackAsTheirConcreteClasses(): void
    {
        $user = ['id' => 1, 'is_bot' => false, 'first_name' => 'A'];
        $telegram = FakeTelegram::create()->reply('getChatAdministrators', [
            ['status' => 'creator', 'user' => $user, 'is_anonymous' => false],
            ['status' => 'administrator', 'user' => $user, 'can_be_edited' => false, 'is_anonymous' => false,
                'can_manage_chat' => true, 'can_delete_messages' => true, 'can_manage_video_chats' => false,
                'can_restrict_members' => true, 'can_promote_members' => false, 'can_change_info' => true,
                'can_invite_users' => true, 'can_post_stories' => false, 'can_edit_stories' => false,
                'can_delete_stories' => false, 'can_send_welcome_messages' => false],
        ]);

        $admins = $telegram->client->getChatAdministrators(chat_id: -100)->value();

        self::assertCount(2, $admins);
        self::assertInstanceOf(ChatMemberOwner::class, $admins[0]);
        self::assertInstanceOf(ChatMemberAdministrator::class, $admins[1]);
        self::assertInstanceOf(User::class, $admins[0]->user);
    }

    public function testScalarResults(): void
    {
        $telegram = FakeTelegram::create()->reply('deleteMessage', true)->reply('getChatMemberCount', 42);

        self::assertTrue($telegram->client->deleteMessage(chat_id: 1, message_id: 2)->value());
        self::assertSame(42, $telegram->client->getChatMemberCount(chat_id: -1)->value());
    }

    public function testAMethodThatAnswersEitherAMessageOrTrue(): void
    {
        $telegram = FakeTelegram::create()->reply('editMessageText', self::MESSAGE)->reply('editMessageText', true);

        self::assertInstanceOf(Message::class, $telegram->client->editMessageText(text: 'x', chat_id: 7, message_id: 5)->value());
        self::assertTrue($telegram->client->editMessageText(text: 'x', inline_message_id: 'abc')->value());
    }

    public function testGetUpdatesGivesTypedUpdates(): void
    {
        $telegram = FakeTelegram::create()->reply('getUpdates', [
            ['update_id' => 10, 'message' => self::MESSAGE],
            ['update_id' => 11, 'edited_message' => self::MESSAGE],
        ]);

        $updates = $telegram->client->getUpdates(timeout: 0)->value();

        self::assertContainsOnlyInstancesOf(Update::class, $updates);
        self::assertSame([10, 11], array_map(static fn (Update $u): int => $u->update_id, $updates));
        self::assertInstanceOf(Message::class, $updates[0]->message);
    }

    public function testAFailedResponseThrowsTheApiException(): void
    {
        $telegram = FakeTelegram::create()->fail('sendMessage', 403, 'Forbidden: bot was blocked by the user');
        $response = $telegram->client->sendMessage(chat_id: 1, text: 'x');

        try {
            $response->value();
            self::fail('value() must throw on a failed response');
        } catch (TelegramApiException $e) {
            self::assertStringContainsString('blocked', $e->getMessage());
        }
    }

    public function testANetworkFailureThrowsToo(): void
    {
        $telegram = FakeTelegram::create()->failNetwork('getMe');

        $this->expectException(TelegramApiException::class);
        $telegram->client->getMe()->value();
    }

    public function testAMethodTheFrameworkDoesNotKnowGivesTheDecodedResult(): void
    {
        $telegram = FakeTelegram::create()->reply('aMethodFromTheFuture', ['x' => 1]);

        $result = $telegram->client->call('aMethodFromTheFuture')->value();

        self::assertEquals((object) ['x' => 1], $result);
    }

    public function testAResultOfTheWrongShapeIsAHydrationErrorNotAWrongObject(): void
    {
        $telegram = FakeTelegram::create()->reply('sendMessage', ['message_id' => 1]); // chat and date are missing

        $this->expectException(HydrationException::class);
        $telegram->client->sendMessage(chat_id: 1, text: 'x')->value();
    }

    public function testBulkResponsesKnowTheirMethodToo(): void
    {
        $telegram = FakeTelegram::create()->reply('sendMessage', self::MESSAGE);

        $results = iterator_to_array($telegram->client->broadcast('sendMessage', [7], ['text' => 'hi']));

        self::assertInstanceOf(Message::class, $results['7']->value());
        self::assertSame('sendMessage', $results['7']->method);
    }

    public function testResponsesBuiltByHandKeepWorkingWithoutAMethod(): void
    {
        $response = new TelegramResponse(true, (object) ['a' => 1]);

        self::assertNull($response->method);
        self::assertEquals((object) ['a' => 1], $response->value());
        self::assertSame('sendMessage', TelegramResponse::fromJson('{"ok":true,"result":true}', 'sendMessage')->method);
    }
}
