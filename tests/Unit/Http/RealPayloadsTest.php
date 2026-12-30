<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Unit\Http;

use Bazzastyle\BazzaBot\Http\ObjectHydrator;
use Bazzastyle\BazzaBot\Tests\Support\{HydrationSnapshot, UnmodelledFields};
use Bazzastyle\BazzaBot\Types\Update;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * tests/Fixtures/telegram/updates/real_*.json are updates recorded from a real (test) bot and anonymised with
 * tools/capture-updates.php. Unlike the hand-written ones they contain whatever Telegram really sends.
 */
final class RealPayloadsTest extends TestCase
{
    /**
     * Fields Telegram still sends next to their replacement. The replacement is modelled; these are deliberately not.
     */
    private const DEPRECATED = [
        'forward_from', 'forward_from_chat', 'forward_from_message_id', 'forward_sender_name', 'forward_date',
        'new_chat_participant', 'new_chat_member', 'left_chat_participant', 'thumb', 'can_manage_voice_chats',
    ];

    /**
     * @return array<string, array{0: string}>
     */
    public static function realFixtures(): array
    {
        $cases = [];
        foreach (HydrationSnapshot::fixtures('updates') as $name => $file) {
            if (str_starts_with($name, 'real_')) {
                $cases[$name] = [$file];
            }
        }

        return $cases;
    }

    #[DataProvider('realFixtures')]
    public function testEveryFieldTelegramSendsIsModelledOrKnownDeprecated(string $file): void
    {
        $raw = json_decode((string) file_get_contents($file), false, 512, JSON_THROW_ON_ERROR);
        $update = ObjectHydrator::hydrate(Update::class, $raw);

        $unknown = array_filter(
            UnmodelledFields::find($raw, $update),
            static fn(string $path): bool => !in_array(substr($path, (int) strrpos($path, '.') + 1), self::DEPRECATED, true),
        );

        self::assertSame([], array_values($unknown), 'Telegram sends fields the types do not model: regenerate the types or add them to DEPRECATED if they are replaced');
    }

    public function testTheRealFixturesAreNotEmptyAndCoverTheMainUpdateKinds(): void
    {
        $kinds = [];
        foreach (self::realFixtures() as [$file]) {
            $raw = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
            unset($raw['update_id']);
            $kinds[array_key_first($raw)] = true;
        }

        foreach (['message', 'callback_query', 'inline_query', 'poll', 'poll_answer', 'message_reaction', 'chat_member', 'my_chat_member', 'chat_join_request'] as $kind) {
            self::assertArrayHasKey($kind, $kinds, $kind . ' has no real fixture');
        }
    }
}
