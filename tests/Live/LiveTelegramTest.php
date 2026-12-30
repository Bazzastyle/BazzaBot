<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Live;

use Bazzastyle\BazzaBot\Http\{InputFile, TelegramClient};
use Bazzastyle\BazzaBot\RateLimit\TelegramRateLimiter;
use Bazzastyle\BazzaBot\Types\{BotFullInfo, ChatFullInfo, ChatMemberAdministrator, ChatMemberOwner, Message, MessageEntity, WebhookInfo};
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Runs the framework against the real Telegram Bot API, with a dedicated test bot and a test group.
 *
 * Needs TELEGRAM_TEST_TOKEN (the test bot's token) and TELEGRAM_TEST_CHAT_ID (a group or private chat the bot can
 * write to, ideally with the bot as administrator so it can delete its own messages); without them every test is
 * skipped. Never point it at a production bot or chat. The messages it sends are prefixed and deleted at the end;
 * a run sends about eight, well inside Telegram's group limit.
 *
 * Run: TELEGRAM_TEST_TOKEN=... TELEGRAM_TEST_CHAT_ID=... vendor/bin/phpunit --testsuite Live
 */
#[Group('live')]
final class LiveTelegramTest extends TestCase
{
    private const PREFIX = '[bazzabot live test] ';

    private TelegramClient $client;
    private int|string $chatId;

    /** @var list<int> Message ids to delete at the end, so the chat stays clean. */
    private array $sent = [];

    protected function setUp(): void
    {
        $token = getenv('TELEGRAM_TEST_TOKEN');
        $chat = getenv('TELEGRAM_TEST_CHAT_ID');
        if ($token === false || $token === '' || $chat === false || $chat === '') {
            self::markTestSkipped('TELEGRAM_TEST_TOKEN and TELEGRAM_TEST_CHAT_ID are not set.');
        }

        $this->chatId = is_numeric($chat) ? (int) $chat : $chat;
        $this->client = new TelegramClient($token, new TelegramRateLimiter());
    }

    protected function tearDown(): void
    {
        if (!isset($this->client)) {
            return;
        }

        foreach ($this->sent as $messageId) {
            // Best effort: a message may already be gone, or the bot may lack the right to delete it.
            $this->client->deleteMessage(chat_id: $this->chatId, message_id: $messageId);
        }
    }

    public function testGetMeIsHydratedAsABotFullInfo(): void
    {
        $me = $this->client->getMe()->value();

        self::assertInstanceOf(BotFullInfo::class, $me);
        self::assertTrue($me->is_bot);
        self::assertNotNull($me->username);
    }

    public function testGetWebhookInfoIsHydrated(): void
    {
        self::assertInstanceOf(WebhookInfo::class, $this->client->getWebhookInfo()->value());
    }

    public function testSendEditAndDeleteARealMessage(): void
    {
        $message = $this->send('hello');

        self::assertSame(self::PREFIX . 'hello', $message->text);
        self::assertSame($this->chatId, $message->chat->id);

        $edited = $this->client->editMessageText(chat_id: $this->chatId, message_id: $message->message_id, text: self::PREFIX . 'edited')->value();
        self::assertInstanceOf(Message::class, $edited);
        self::assertSame(self::PREFIX . 'edited', $edited->text);

        self::assertTrue($this->client->deleteMessage(chat_id: $this->chatId, message_id: $message->message_id)->value());
    }

    public function testEntitiesComeBackAsTypedObjects(): void
    {
        $message = $this->client->sendMessage(
            chat_id: $this->chatId,
            text: self::PREFIX . 'bold and link',
            parse_mode: 'HTML',
        )->value();
        self::assertInstanceOf(Message::class, $message);
        $this->sent[] = $message->message_id;

        $withEntities = $this->client->sendMessage(
            chat_id: $this->chatId,
            text: self::PREFIX . '<b>bold</b> <a href="https://example.com">link</a>',
            parse_mode: 'HTML',
        )->value();
        self::assertInstanceOf(Message::class, $withEntities);
        $this->sent[] = $withEntities->message_id;

        self::assertIsArray($withEntities->entities);
        self::assertContainsOnlyInstancesOf(MessageEntity::class, $withEntities->entities);
        self::assertSame(['bold', 'text_link'], array_map(static fn (MessageEntity $e): string => $e->type, $withEntities->entities));
    }

    public function testAnApiErrorIsReturnedNotThrown(): void
    {
        $response = $this->client->sendMessage(chat_id: 1, text: self::PREFIX . 'nobody');

        self::assertFalse($response->ok);
        self::assertContains($response->errorCode, [400, 403]);
        self::assertNotNull($response->description);
    }

    public function testChatInformationIsHydrated(): void
    {
        $chat = $this->client->getChat(chat_id: $this->chatId)->value();
        self::assertInstanceOf(ChatFullInfo::class, $chat);
        self::assertSame($this->chatId, $chat->id);

        self::assertGreaterThan(0, $this->client->getChatMemberCount(chat_id: $this->chatId)->value());

        $admins = $this->client->getChatAdministrators(chat_id: $this->chatId);
        if (!$admins->ok) {
            self::markTestSkipped('getChatAdministrators is not available for this chat (a private chat has none).');
        }
        foreach ($admins->value() as $admin) {
            self::assertTrue($admin instanceof ChatMemberOwner || $admin instanceof ChatMemberAdministrator);
        }
    }

    public function testCallManySendsConcurrentlyAndKeepsTheKeys(): void
    {
        $responses = $this->client->callMany([
            'a' => ['method' => 'sendMessage', 'params' => ['chat_id' => $this->chatId, 'text' => self::PREFIX . 'bulk a']],
            'b' => ['method' => 'sendMessage', 'params' => ['chat_id' => $this->chatId, 'text' => self::PREFIX . 'bulk b']],
        ]);

        self::assertSame(['a', 'b'], array_keys($responses));
        foreach ($responses as $response) {
            self::assertTrue($response->ok, (string) $response->description);
            $message = $response->value();
            self::assertInstanceOf(Message::class, $message);
            $this->sent[] = $message->message_id;
        }
    }

    public function testALocalFileIsUploaded(): void
    {
        $path = sys_get_temp_dir() . '/bazzabot-live-' . bin2hex(random_bytes(4)) . '.txt';
        file_put_contents($path, "bazzabot live test\n");

        try {
            $message = $this->client->sendDocument(chat_id: $this->chatId, document: new InputFile($path, 'live-test.txt'))->value();
        } finally {
            unlink($path);
        }

        self::assertInstanceOf(Message::class, $message);
        $this->sent[] = $message->message_id;
        self::assertSame('live-test.txt', $message->document?->file_name);
    }

    public function testAForwardedMessageCarriesATypedOrigin(): void
    {
        $original = $this->send('to forward');

        $forwarded = $this->client->forwardMessage(
            chat_id: $this->chatId,
            from_chat_id: $this->chatId,
            message_id: $original->message_id,
        )->value();

        self::assertInstanceOf(Message::class, $forwarded);
        $this->sent[] = $forwarded->message_id;
        self::assertNotNull($forwarded->forward_origin);
        self::assertIsObject($forwarded->forward_origin, 'a known origin type is hydrated, not left as an array');
    }

    /**
     * Sends a prefixed text message and remembers it for clean-up.
     *
     * @param string $text Text after the prefix.
     * @return Message The sent message.
     */
    private function send(string $text): Message
    {
        $message = $this->client->sendMessage(chat_id: $this->chatId, text: self::PREFIX . $text)->value();
        self::assertInstanceOf(Message::class, $message);
        $this->sent[] = $message->message_id;

        return $message;
    }
}
