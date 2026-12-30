<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Unit\Http;

use Bazzastyle\BazzaBot\Exception\HydrationException;
use Bazzastyle\BazzaBot\Http\ObjectHydrator;
use Bazzastyle\BazzaBot\Types\{CallbackQuery, Chat, InaccessibleMessage, ChatMemberBanned, ChatMemberLeft, ChatMemberMember, ChatMemberOwner, InlineKeyboardButton, InlineKeyboardMarkup, Message, MessageEntity, MessageOriginUser, User};
use PHPUnit\Framework\TestCase;

final class ObjectHydratorTest extends TestCase
{
    public function testHydratesAFlatObject(): void
    {
        $user = ObjectHydrator::hydrate(User::class, (object) [
            'id' => 7, 'is_bot' => false, 'first_name' => 'Mario', 'username' => 'mario',
        ]);

        self::assertSame(7, $user->id);
        self::assertSame('mario', $user->username);
        self::assertNull($user->last_name);
    }

    public function testHydratesNestedConcreteTypesRecursively(): void
    {
        $message = ObjectHydrator::hydrate(Message::class, $this->decode('{
            "message_id": 1, "date": 100,
            "chat": {"id": -5, "type": "supergroup", "title": "Group"},
            "from": {"id": 7, "is_bot": false, "first_name": "Mario"},
            "reply_to_message": {"message_id": 0, "date": 90, "chat": {"id": -5, "type": "supergroup"}},
            "text": "hi"
        }'));

        self::assertInstanceOf(Chat::class, $message->chat);
        self::assertSame('Group', $message->chat->title);
        self::assertInstanceOf(User::class, $message->from);
        self::assertInstanceOf(Message::class, $message->reply_to_message);
        self::assertInstanceOf(Chat::class, $message->reply_to_message->chat);
    }

    public function testListsAndAbstractFieldsAreTypedToo(): void
    {
        $message = ObjectHydrator::hydrate(Message::class, $this->decode('{
            "message_id": 1, "date": 100, "chat": {"id": 1, "type": "private"},
            "forward_origin": {"type": "user", "date": 5, "sender_user": {"id": 2, "is_bot": false, "first_name": "X"}},
            "entities": [{"type": "bold", "offset": 0, "length": 2}, {"type": "italic", "offset": 3, "length": 1}]
        }'));

        self::assertInstanceOf(MessageOriginUser::class, $message->forward_origin);
        self::assertSame(2, $message->forward_origin->sender_user->id);
        self::assertContainsOnlyInstancesOf(MessageEntity::class, $message->entities);
        self::assertSame(['bold', 'italic'], array_map(static fn (MessageEntity $e): string => $e->type, $message->entities));
    }

    public function testListsOfListsAreHydratedAtEveryLevel(): void
    {
        $markup = ObjectHydrator::hydrate(InlineKeyboardMarkup::class, $this->decode(
            '{"inline_keyboard": [[{"text": "A", "callback_data": "a"}, {"text": "B", "callback_data": "b"}], [{"text": "C", "url": "https://x.y"}]]}',
        ));

        self::assertCount(2, $markup->inline_keyboard);
        self::assertContainsOnlyInstancesOf(InlineKeyboardButton::class, $markup->inline_keyboard[0]);
        self::assertSame('https://x.y', $markup->inline_keyboard[1][0]->url);
    }

    public function testEveryChatMemberVariantIsToldApartByItsStatus(): void
    {
        $user = '{"id": 1, "is_bot": false, "first_name": "A"}';
        $expected = [
            'creator' => [ChatMemberOwner::class, ', "is_anonymous": false'],
            'member' => [ChatMemberMember::class, ''],
            'left' => [ChatMemberLeft::class, ''],
            'kicked' => [ChatMemberBanned::class, ', "until_date": 0'],
        ];

        foreach ($expected as $status => [$class, $extra]) {
            $member = ObjectHydrator::hydrateAs(['ChatMember'], $this->decode('{"status": "' . $status . '", "user": ' . $user . $extra . '}'));
            self::assertInstanceOf($class, $member, $status);
        }
    }

    public function testAnUnknownOrMissingDiscriminatorKeepsAPlainArray(): void
    {
        // A subtype a newer Bot API might add must not break today's code.
        $future = ObjectHydrator::hydrateAs(['ChatMember'], $this->decode('{"status": "a_status_from_the_future", "user": {"id": 1}}'));
        $missing = ObjectHydrator::hydrateAs(['ChatMember'], $this->decode('{"user": {"id": 1}}'));

        self::assertSame(['status' => 'a_status_from_the_future', 'user' => ['id' => 1]], $future);
        self::assertSame(['user' => ['id' => 1]], $missing);
    }

    public function testTheHydratedGraphSerialisesBackToTheSamePayload(): void
    {
        $payload = '{"message_id":1,"date":100,"chat":{"id":-5,"type":"supergroup","title":"G"},'
            . '"forward_origin":{"type":"channel","date":5,"chat":{"id":-9,"type":"channel"},"message_id":3},'
            . '"entities":[{"type":"bold","offset":0,"length":2},{"type":"text_link","offset":3,"length":4,"url":"https://a.b"}],'
            . '"photo":[{"file_id":"a","file_unique_id":"u","width":1,"height":2}],'
            . '"reply_markup":{"inline_keyboard":[[{"text":"A","callback_data":"a"}]]},"text":"hi"}';

        $message = ObjectHydrator::hydrate(Message::class, $this->decode($payload));

        self::assertJsonStringEqualsJsonString($payload, (string) json_encode($message));
    }

    public function testHydrateAsHandlesListsScalarsAndAlternatives(): void
    {
        $users = ObjectHydrator::hydrateAs(['Array<User>'], json_decode('[{"id":1,"is_bot":false,"first_name":"A"},{"id":2,"is_bot":true,"first_name":"B"}]'));
        self::assertContainsOnlyInstancesOf(User::class, $users);
        self::assertCount(2, $users);

        self::assertTrue(ObjectHydrator::hydrateAs(['bool'], true));
        self::assertSame('abc', ObjectHydrator::hydrateAs(['string'], 'abc'));
        self::assertTrue(ObjectHydrator::hydrateAs(['Message', 'bool'], true), 'editMessageText answering true');
        self::assertInstanceOf(
            Message::class,
            ObjectHydrator::hydrateAs(['Message', 'bool'], $this->decode('{"message_id":1,"date":1,"chat":{"id":1,"type":"private"}}')),
        );
    }

    public function testUnknownFieldsAreIgnored(): void
    {
        $chat = ObjectHydrator::hydrate(Chat::class, (object) [
            'id' => 1, 'type' => 'private', 'a_field_from_a_future_bot_api' => 'x',
        ]);

        self::assertSame(1, $chat->id);
    }

    public function testMissingRequiredFieldThrows(): void
    {
        $this->expectException(HydrationException::class);
        $this->expectExceptionMessage('User: required field "first_name" is missing');

        ObjectHydrator::hydrate(User::class, (object) ['id' => 1, 'is_bot' => false]);
    }

    public function testWrongFieldTypeThrowsHydrationException(): void
    {
        $this->expectException(HydrationException::class);

        ObjectHydrator::hydrate(User::class, (object) ['id' => 'not-a-number', 'is_bot' => false, 'first_name' => 'X']);
    }

    public function testAWrongFieldTypeIsReportedWithTheShortClassNameAndNoCode(): void
    {
        try {
            ObjectHydrator::hydrate(User::class, (object) ['id' => 'not-a-number', 'is_bot' => false, 'first_name' => 'X']);
            self::fail('HydrationException expected');
        } catch (HydrationException $e) {
            self::assertStringStartsWith('User: ', $e->getMessage());
            self::assertSame(0, $e->getCode());
            self::assertInstanceOf(\TypeError::class, $e->getPrevious());
        }
    }

    public function testALooseListIsReindexedWhenItIsHydrated(): void
    {
        $users = ObjectHydrator::hydrateAs(['Array<User>'], ['a' => $this->decode('{"id":1,"is_bot":false,"first_name":"A"}'), 'b' => $this->decode('{"id":2,"is_bot":false,"first_name":"B"}')]);

        self::assertIsArray($users);
        self::assertSame([0, 1], array_keys($users));
    }

    public function testAcceptsAnAssociativeArray(): void
    {
        $chat = ObjectHydrator::hydrate(Chat::class, ['id' => 3, 'type' => 'private']);

        self::assertSame(3, $chat->id);
    }

    public function testRefusesNonInstantiableClasses(): void
    {
        $this->expectException(HydrationException::class);

        ObjectHydrator::hydrate(\Bazzastyle\BazzaBot\Types\MessageOrigin::class, (object) []);
    }

    public function testHydrateListKeepsOrderAndRejectsNonObjects(): void
    {
        $users = ObjectHydrator::hydrateList(User::class, [
            (object) ['id' => 1, 'is_bot' => false, 'first_name' => 'A'],
            (object) ['id' => 2, 'is_bot' => true, 'first_name' => 'B'],
        ]);

        self::assertSame([1, 2], array_map(static fn (User $u): int => $u->id, $users));

        $this->expectException(HydrationException::class);
        ObjectHydrator::hydrateList(User::class, ['nope']);
    }

    public function testAMaybeInaccessibleMessageIsToldApartByItsDate(): void
    {
        $accessible = ObjectHydrator::hydrate(CallbackQuery::class, $this->decode('{
            "id": "1", "chat_instance": "c",
            "from": {"id": 7, "is_bot": false, "first_name": "Mario"},
            "message": {"message_id": 5, "date": 1752900000, "chat": {"id": 7, "type": "private"}, "text": "hi"}
        }'));
        $inaccessible = ObjectHydrator::hydrate(CallbackQuery::class, $this->decode('{
            "id": "2", "chat_instance": "c",
            "from": {"id": 7, "is_bot": false, "first_name": "Mario"},
            "message": {"message_id": 5, "date": 0, "chat": {"id": 7, "type": "private"}}
        }'));
        $unknown = ObjectHydrator::hydrate(CallbackQuery::class, $this->decode('{
            "id": "3", "chat_instance": "c",
            "from": {"id": 7, "is_bot": false, "first_name": "Mario"},
            "message": {"message_id": 5, "chat": {"id": 7, "type": "private"}}
        }'));

        self::assertInstanceOf(Message::class, $accessible->message);
        self::assertSame('hi', $accessible->message->text);
        self::assertInstanceOf(InaccessibleMessage::class, $inaccessible->message);
        self::assertSame(5, $inaccessible->message->message_id);
        self::assertInstanceOf(Chat::class, $inaccessible->message->chat);
        self::assertIsArray($unknown->message, 'without a date nothing can be decided: it stays an array');
    }

    public function testAPinnedMessageIsHydratedAsWell(): void
    {
        $message = ObjectHydrator::hydrate(Message::class, $this->decode('{
            "message_id": 9, "date": 100, "chat": {"id": -5, "type": "supergroup", "title": "G"},
            "pinned_message": {"message_id": 3, "date": 50, "chat": {"id": -5, "type": "supergroup", "title": "G"}, "text": "pinned"}
        }'));

        self::assertInstanceOf(Message::class, $message->pinned_message);
        self::assertSame('pinned', $message->pinned_message->text);
    }

    private function decode(string $json): \stdClass
    {
        return json_decode($json, false, 512, JSON_THROW_ON_ERROR);
    }
}
