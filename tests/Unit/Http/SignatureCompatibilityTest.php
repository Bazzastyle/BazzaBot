<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Unit\Http;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../tools/lib/signature-support.php';

/**
 * Guards the generated methods against silent breaking changes: positional
 * callers must keep working after a regeneration from a newer Bot API spec.
 */
final class SignatureCompatibilityTest extends TestCase
{
    public function testGeneratedSignaturesDoNotBreakTheRecordedBaseline(): void
    {
        $baseline = json_decode((string) file_get_contents(\signatureBaselinePath()), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(
            [],
            \findBreakingChanges($baseline, \snapshotGeneratedMethods()),
            'A regeneration changed a signature incompatibly. If intentional, release a major version '
            . 'and record the new baseline with tools/snapshot-signatures.php.',
        );
    }

    public function testBaselineCoversEveryGeneratedMethod(): void
    {
        $baseline = json_decode((string) file_get_contents(\signatureBaselinePath()), true, 512, JSON_THROW_ON_ERROR);

        // A method missing from the baseline would be invisible to the check above.
        self::assertSame([], array_values(array_diff(array_keys(\snapshotGeneratedMethods()), array_keys($baseline))));
    }

    public function testRemovedMethodIsReported(): void
    {
        $problems = \findBreakingChanges(['sendX' => self::method([['a', ['int'], false]])], []);

        self::assertSame(['sendX(): method removed'], $problems);
    }

    public function testReorderedParametersAreReported(): void
    {
        $old = ['sendX' => self::method([['chat_id', ['int'], false], ['text', ['string'], false]])];
        $new = ['sendX' => self::method([['text', ['string'], false], ['chat_id', ['int'], true]])];

        $problems = \findBreakingChanges($old, $new);

        self::assertCount(2, $problems);
        self::assertStringContainsString('position 0 changed from $chat_id to $text', $problems[0]);
    }

    public function testNewRequiredParameterIsReportedButNewOptionalOneIsNot(): void
    {
        $old = ['sendX' => self::method([['a', ['int'], false]])];

        self::assertSame([], \findBreakingChanges($old, ['sendX' => self::method([['a', ['int'], false], ['b', ['int', 'null'], true]])]));
        self::assertSame(
            ['sendX(): new required parameter $b'],
            \findBreakingChanges($old, ['sendX' => self::method([['a', ['int'], false], ['b', ['int'], false]])]),
        );
    }

    public function testOptionalBecomingRequiredIsReported(): void
    {
        $old = ['sendX' => self::method([['a', ['int', 'null'], true]])];
        $new = ['sendX' => self::method([['a', ['int', 'null'], false]])];

        self::assertSame(['sendX(): parameter $a became required'], \findBreakingChanges($old, $new));
    }

    public function testNarrowedTypeIsReportedButWidenedOneIsNot(): void
    {
        $old = ['sendX' => self::method([['a', ['int', 'string'], false]])];

        self::assertSame(
            ['sendX(): parameter $a no longer accepts string'],
            \findBreakingChanges($old, ['sendX' => self::method([['a', ['int'], false]])]),
        );
        self::assertSame([], \findBreakingChanges($old, ['sendX' => self::method([['a', ['array', 'int', 'string'], false]])]));
    }

    public function testRequiredBecomingOptionalIsCompatible(): void
    {
        $old = ['sendX' => self::method([['a', ['int'], false]])];
        $new = ['sendX' => self::method([['a', ['int', 'null'], true]])];

        self::assertSame([], \findBreakingChanges($old, $new));
    }

    public function testRemovedParameterAndChangedReturnTypeAreReported(): void
    {
        $old = ['sendX' => self::method([['a', ['int'], false], ['b', ['int'], true]])];
        $new = ['sendX' => ['params' => [['name' => 'a', 'types' => ['int'], 'optional' => false]], 'return' => ['array']]];

        $problems = \findBreakingChanges($old, $new);

        self::assertCount(2, $problems);
        self::assertStringContainsString('return type changed', $problems[0]);
        self::assertStringContainsString('parameter $b (position 1) removed', $problems[1]);
    }

    /**
     * @param array<int, array{0: string, 1: array<int, string>, 2: bool}> $params [name, types, optional]
     * @return array{params: array<int, array{name: string, types: array<int, string>, optional: bool}>, return: array<int, string>}
     */
    private static function method(array $params): array
    {
        return [
            'params' => array_map(
                static fn (array $p): array => ['name' => $p[0], 'types' => $p[1], 'optional' => $p[2]],
                $params,
            ),
            'return' => ['Bazzastyle\\BazzaBot\\Http\\TelegramResponse'],
        ];
    }
}
