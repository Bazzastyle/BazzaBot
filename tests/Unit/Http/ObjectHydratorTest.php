<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Unit\Http;

use Bazzastyle\BazzaBot\Exception\HydrationException;
use Bazzastyle\BazzaBot\Http\ObjectHydrator;
use Bazzastyle\BazzaBot\Types\{Chat, Message, User};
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

    public function testAbstractAndListFieldsStayPlainArrays(): void
    {
        $message = ObjectHydrator::hydrate(Message::class, $this->decode('{
            "message_id": 1, "date": 100, "chat": {"id": 1, "type": "private"},
            "forward_origin": {"type": "user", "date": 5, "sender_user": {"id": 2, "is_bot": false, "first_name": "X"}},
            "entities": [{"type": "bold", "offset": 0, "length": 2}]
        }'));

        // MessageOrigin is an interface: the concrete variant is not guessed.
        self::assertSame('user', $message->forward_origin['type']);
        self::assertSame(2, $message->forward_origin['sender_user']['id']);
        self::assertSame([['type' => 'bold', 'offset' => 0, 'length' => 2]], $message->entities);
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

    private function decode(string $json): \stdClass
    {
        return json_decode($json, false, 512, JSON_THROW_ON_ERROR);
    }
}
