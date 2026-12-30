<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Unit\Update;

use Bazzastyle\BazzaBot\Exception\InvalidUpdateException;
use Bazzastyle\BazzaBot\Types\{Chat, Message, User};
use Bazzastyle\BazzaBot\Update\{Update, UpdateType};
use PHPUnit\Framework\TestCase;

final class UpdateTest extends TestCase
{
    public function testParsesMessageCommand(): void
    {
        $update = Update::fromJson($this->fixture('update-message.json'));

        self::assertSame(UpdateType::Message, $update->type);
        self::assertSame(111, $update->getChatId());
        self::assertSame(111, $update->getFromId());
        self::assertSame('mario_rossi', $update->getFromUsername());
        self::assertSame(42, $update->getMessageId());
        self::assertTrue($update->isCommand());
        self::assertSame('start', $update->getCommand());
        self::assertSame('hello world', $update->getCommandArgs());
        self::assertFalse($update->isGroupChat());
        self::assertNull($update->getCallbackData());
    }

    public function testMessageIdChatTypeAndCommandArgsOfACallbackQueryComeFromItsMessage(): void
    {
        $update = Update::fromJson((string) json_encode([
            'update_id' => 1,
            'callback_query' => [
                'id' => 'cb',
                'from' => ['id' => 5, 'is_bot' => false, 'first_name' => 'A'],
                'message' => ['message_id' => 77, 'date' => 0, 'chat' => ['id' => -100123, 'type' => 'supergroup'], 'text' => '/x y'],
                'chat_instance' => 'ci',
                'data' => 'd',
            ],
        ]));

        self::assertSame(77, $update->getMessageId());
        self::assertTrue($update->isGroupChat());
        self::assertNull($update->getCommandArgs(), 'a callback query has no text of its own, so no command arguments');
    }

    public function testParsesCallbackQuery(): void
    {
        $update = Update::fromJson($this->fixture('update-callback.json'));

        self::assertSame(UpdateType::CallbackQuery, $update->type);
        self::assertSame('callback123', $update->getCallbackQueryId());
        self::assertSame('menu:main', $update->getCallbackData());
        self::assertSame(222, $update->getChatId());
        self::assertSame(222, $update->getFromId());
        self::assertFalse($update->isCommand());
    }

    public function testGuestMessageIsDetectedAndUsableAsAnOrdinaryMessage(): void
    {
        $update = Update::fromJson((string) json_encode([
            'update_id' => 100003,
            'guest_message' => [
                'message_id' => 7,
                'date' => 0,
                'chat' => ['id' => 333, 'type' => 'private'],
                'from' => ['id' => 333, 'is_bot' => false, 'first_name' => 'G'],
                'text' => '/start hello',
            ],
        ]));

        self::assertSame(UpdateType::GuestMessage, $update->type);
        self::assertSame(333, $update->getChatId());
        self::assertSame(333, $update->getFromId());
        self::assertSame(7, $update->getMessageId());
        self::assertTrue($update->isCommand());
        self::assertSame('start', $update->getCommand());
        self::assertSame('hello', $update->getCommandArgs());
    }

    public function testWidgetQueriesAreDetectedAndExposeTheSender(): void
    {
        foreach (['widget_query' => UpdateType::WidgetQuery, 'shared_widget_query' => UpdateType::SharedWidgetQuery] as $key => $type) {
            $update = Update::fromJson((string) json_encode([
                'update_id' => 100004,
                $key => [
                    'id' => 'w1',
                    'from' => ['id' => 444, 'is_bot' => false, 'first_name' => 'W'],
                    'data' => 'x',
                ],
            ]));

            self::assertSame($type, $update->type);
            self::assertSame(444, $update->getFromId());
        }
    }

    public function testRejectsPayloadMissingUpdateId(): void
    {
        $this->expectException(InvalidUpdateException::class);
        Update::fromJson('{"message": {}}');
    }

    public function testRejectsMalformedJson(): void
    {
        $this->expectException(InvalidUpdateException::class);
        Update::fromJson('not json at all');
    }

    public function testTypedAccessorsReturnTypesObjects(): void
    {
        $update = Update::fromJson($this->fixture('update-message.json'));

        self::assertInstanceOf(Message::class, $update->getMessage());
        self::assertSame(42, $update->getMessage()->message_id);
        self::assertInstanceOf(User::class, $update->getFrom());
        self::assertSame('Mario', $update->getFrom()->first_name);
        self::assertInstanceOf(Chat::class, $update->getChat());
        self::assertSame('private', $update->getChat()->type);
        // Built once, then reused.
        self::assertSame($update->getMessage(), $update->getMessage());
    }

    public function testTypedAccessorsUseTheMessageAttachedToACallbackQuery(): void
    {
        $update = Update::fromJson($this->fixture('update-callback.json'));

        self::assertSame(55, $update->getMessage()->message_id);
        self::assertSame(222, $update->getChat()->id);
        self::assertSame(222, $update->getFrom()->id);
    }

    public function testTypedAccessorsReturnNullWhenTheUpdateHasNothingToType(): void
    {
        $update = Update::fromJson('{"update_id":1,"poll":{"id":"x"}}');

        self::assertNull($update->getMessage());
        self::assertNull($update->getFrom());
        self::assertNull($update->getChat());
    }

    public function testACommandMustStartTheText(): void
    {
        self::assertNull($this->textUpdate('please run /start now')->getCommand());
        self::assertNull($this->textUpdate('please run /start now')->getCommandArgs());
        self::assertSame('start', $this->textUpdate('/start now')->getCommand());
        self::assertSame('start', $this->textUpdate('/start@MyBot now')->getCommand());
    }

    public function testCommandArgumentsSkipEveryLeadingSpaceButKeepTheRest(): void
    {
        self::assertSame('two  words', $this->textUpdate('/ban    two  words')->getCommandArgs());
        self::assertNull($this->textUpdate('/ban')->getCommandArgs());
        self::assertNull($this->textUpdate('two words but no command')->getCommandArgs());
    }

    private function textUpdate(string $text): Update
    {
        return Update::fromJson((string) json_encode([
            'update_id' => 1,
            'message' => ['message_id' => 1, 'date' => 1, 'chat' => ['id' => 1, 'type' => 'private'], 'text' => $text],
        ]));
    }

    private function fixture(string $name): string
    {
        return (string) file_get_contents(__DIR__ . '/../../Fixtures/' . $name);
    }
}
