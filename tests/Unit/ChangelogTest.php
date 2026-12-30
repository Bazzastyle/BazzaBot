<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Unit;

use PHPUnit\Framework\TestCase;

/** Keeps CHANGELOG.md and VERSIONING.md in the shape the release procedure relies on. */
final class ChangelogTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    public function testChangelogStartsWithAnUnreleasedSection(): void
    {
        $headings = $this->releaseHeadings();

        self::assertNotEmpty($headings);
        self::assertSame('Non rilasciato', $headings[0][0], 'unreleased changes always come first');
    }

    public function testEveryReleaseHeadingHasAVersionAndADate(): void
    {
        foreach (array_slice($this->releaseHeadings(), 1) as [$version, $line]) {
            self::assertMatchesRegularExpression('/^\d+\.\d+(\.\d+)?$/', $version, $line);
            self::assertMatchesRegularExpression('/^## \[[^\]]+\] - \d{4}-\d{2}-\d{2}/', $line);
        }
    }

    public function testReleasesAreInDescendingOrder(): void
    {
        $versions = array_map(static fn (array $h): string => $h[0], array_slice($this->releaseHeadings(), 1));
        $sorted = $versions;
        usort($sorted, static fn (string $a, string $b): int => version_compare($b, $a));

        self::assertSame($sorted, $versions);
    }

    public function testEveryReleaseHasALinkReference(): void
    {
        $text = (string) file_get_contents(self::ROOT . '/CHANGELOG.md');

        foreach ($this->releaseHeadings() as [$version]) {
            self::assertStringContainsString("[{$version}]: https://", $text, "missing link reference for {$version}");
        }
    }

    public function testVersioningPolicyIsLinkedFromTheReadme(): void
    {
        $readme = (string) file_get_contents(self::ROOT . '/README.md');

        self::assertFileExists(self::ROOT . '/VERSIONING.md');
        self::assertStringContainsString('VERSIONING.md', $readme);
        self::assertStringContainsString('CHANGELOG.md', $readme);

        $english = (string) file_get_contents(self::ROOT . '/README.en.md');
        self::assertStringContainsString('VERSIONING.md', $english);
        self::assertStringContainsString('CHANGELOG.md', $english);
    }

    public function testComposerJsonDoesNotHardcodeAVersion(): void
    {
        $composer = json_decode((string) file_get_contents(self::ROOT . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);

        self::assertArrayNotHasKey('version', $composer, 'the version comes from the git tag');
    }

    /**
     * @return array<int, array{0: string, 1: string}> [version or label, full heading line]
     */
    private function releaseHeadings(): array
    {
        $out = [];
        foreach (explode("\n", (string) file_get_contents(self::ROOT . '/CHANGELOG.md')) as $line) {
            if (preg_match('/^## \[([^\]]+)\]/', $line, $m) === 1) {
                $out[] = [$m[1], $line];
            }
        }

        return $out;
    }
}
