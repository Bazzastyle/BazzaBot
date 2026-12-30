<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Unit\Http;

use Bazzastyle\BazzaBot\Tests\Support\HydrationSnapshot;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The shape of what ObjectHydrator builds from realistic Telegram payloads must not change by accident.
 *
 * A failure here means a returned value changed shape (for example a list became a list of objects). That is a
 * breaking change for whoever reads it (see VERSIONING.md): if it is intended, decide the version, write the
 * CHANGELOG entry and run `php tools/snapshot-hydration.php`.
 */
final class HydrationSnapshotTest extends TestCase
{
    private const SNAPSHOTS = __DIR__ . '/../../Fixtures/telegram/snapshots/';

    /** @var array<string, string>|null */
    private static ?array $generated = null;

    /**
     * @return array<string, array{0: string}>
     */
    public static function snapshots(): array
    {
        $cases = [];
        foreach (array_keys(self::generated()) as $relative) {
            $cases[$relative] = [$relative];
        }

        return $cases;
    }

    #[DataProvider('snapshots')]
    public function testShapeMatchesTheCommittedSnapshot(string $relative): void
    {
        $path = self::SNAPSHOTS . $relative;
        self::assertFileExists($path, 'no snapshot yet: run php tools/snapshot-hydration.php');

        self::assertSame(
            (string) file_get_contents($path),
            self::generated()[$relative],
            $relative . ': the hydrated shape changed. If intended, see the class comment and run php tools/snapshot-hydration.php',
        );
    }

    public function testEverySnapshotStillHasAFixture(): void
    {
        $onDisk = [];
        foreach (glob(self::SNAPSHOTS . '*/*.json') ?: [] as $path) {
            $onDisk[] = substr($path, strlen(self::SNAPSHOTS));
        }
        sort($onDisk);
        $expected = array_keys(self::generated());
        sort($expected);

        self::assertSame($expected, $onDisk, 'orphan or missing snapshots: run php tools/snapshot-hydration.php');
    }

    public function testTheFixturesCoverTheTypesThatMatter(): void
    {
        $seen = [];
        $walk = static function (mixed $node) use (&$walk, &$seen): void {
            if (is_array($node)) {
                if (isset($node['@'])) {
                    $seen[(string) $node['@']] = true;
                }
                array_map($walk, $node);
            }
        };
        foreach (self::generated() as $json) {
            $walk(json_decode($json, true, 512, JSON_THROW_ON_ERROR));
        }

        $required = [
            // the four ways a message can be forwarded
            'MessageOriginUser', 'MessageOriginHiddenUser', 'MessageOriginChannel', 'MessageOriginChat',
            // every kind of chat member
            'ChatMemberOwner', 'ChatMemberAdministrator', 'ChatMemberMember', 'ChatMemberRestricted', 'ChatMemberLeft', 'ChatMemberBanned',
            // reactions, lists of objects, lists of lists
            'ReactionTypeEmoji', 'ReactionTypeCustomEmoji', 'MessageEntity', 'PhotoSize', 'InlineKeyboardMarkup', 'InlineKeyboardButton',
            'UserProfilePhotos', 'PollOption',
            // the message a callback query is attached to, accessible or not
            'InaccessibleMessage', 'CallbackQuery',
            // what stays a plain array: an abstract value this version does not know
            'array',
        ];

        self::assertSame([], array_values(array_diff($required, array_keys($seen))), 'a fixture for these types is missing');
    }

    /**
     * @return array<string, string>
     */
    private static function generated(): array
    {
        return self::$generated ??= HydrationSnapshot::generate();
    }
}
