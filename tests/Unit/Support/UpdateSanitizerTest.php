<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Unit\Support;

use Bazzastyle\BazzaBot\Tests\Support\UpdateSanitizer;
use PHPUnit\Framework\TestCase;

final class UpdateSanitizerTest extends TestCase
{
    /** @return array<string, mixed> */
    private function update(): array
    {
        return [
            'update_id' => 1,
            'message' => [
                'message_id' => 42,
                'from' => ['id' => 555111, 'is_bot' => false, 'first_name' => 'Marianna', 'username' => 'marianna_rossi'],
                'chat' => ['id' => -1001234567890, 'title' => 'Famiglia Rossi', 'type' => 'supergroup'],
                'date' => 1700000000,
                'text' => 'ciao /start',
                'entities' => [['offset' => 5, 'length' => 6, 'type' => 'bot_command']],
                'photo' => [['file_id' => 'AgACAgQAAxkBAAI', 'file_unique_id' => 'AQAD1234', 'width' => 90, 'height' => 51]],
                'reply_to_message' => [
                    'message_id' => 41,
                    'from' => ['id' => 555111, 'is_bot' => false, 'first_name' => 'Marianna'],
                    'chat' => ['id' => -1001234567890, 'title' => 'Famiglia Rossi', 'type' => 'supergroup'],
                    'date' => 1699999999,
                ],
            ],
        ];
    }

    public function testIdentitiesAreReplacedAndTheStructureIsKept(): void
    {
        $sanitizer = new UpdateSanitizer();
        $clean = $sanitizer->sanitize($this->update());

        self::assertSame([], $sanitizer->leaks($clean));
        self::assertSame(42, $clean['message']['message_id']);
        self::assertSame(1700000000, $clean['message']['date']);
        self::assertSame('ciao /start', $clean['message']['text']);
        self::assertSame($this->update()['message']['entities'], $clean['message']['entities']);
        self::assertNotSame(555111, $clean['message']['from']['id']);
        self::assertSame('supergroup', $clean['message']['chat']['type']);
        self::assertLessThan(-1_000_000_000_000, $clean['message']['chat']['id'], 'a supergroup stays a -100... id');
        self::assertFalse($clean['message']['from']['is_bot']);
    }

    public function testTheSameRealValueGetsTheSameFakeOne(): void
    {
        $clean = (new UpdateSanitizer())->sanitize($this->update());

        self::assertSame($clean['message']['from']['id'], $clean['message']['reply_to_message']['from']['id']);
        self::assertSame($clean['message']['chat']['id'], $clean['message']['reply_to_message']['chat']['id']);
        self::assertSame($clean['message']['from']['first_name'], $clean['message']['reply_to_message']['from']['first_name']);
    }

    public function testLeaksAreReported(): void
    {
        $sanitizer = new UpdateSanitizer();
        $sanitizer->sanitize($this->update());

        $dirty = ['message' => ['text' => 'scritto da marianna_rossi']];

        self::assertSame(['marianna_rossi'], $sanitizer->leaks($dirty));
    }
}
