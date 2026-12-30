<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Keeps the README table of contents honest: every entry links to a heading that exists, and every
 * heading is listed. The anchors are computed the way GitHub does it.
 */
final class ReadmeTest extends TestCase
{
    /** @return array<string, array{0: string, 1: string}> */
    public static function readmes(): array
    {
        return ['italian' => ['README.md', 'Indice'], 'english' => ['README.en.md', 'Contents']];
    }

    #[DataProvider('readmes')]
    public function testTableOfContentsMatchesTheHeadings(string $file, string $tocTitle): void
    {
        $lines = explode("\n", (string) file_get_contents(dirname(__DIR__, 2) . '/' . $file));

        $anchors = [];
        $toc = [];
        $inFence = false;
        $seen = [];
        foreach ($lines as $line) {
            if (str_starts_with($line, '```')) {
                $inFence = !$inFence;
                continue;
            }
            if ($inFence) {
                continue;
            }
            if (preg_match('/^(#{2,3}) (.+)$/', $line, $m) === 1 && trim($m[2]) !== $tocTitle) {
                $slug = str_replace(' ', '-', (string) preg_replace('/[^\w\s\-]/u', '', mb_strtolower(trim($m[2]))));
                $n = $seen[$slug] ?? 0;
                $seen[$slug] = $n + 1;
                $anchors[] = $n === 0 ? $slug : $slug . '-' . $n;
            }
            if (preg_match('/^\s*- \[[^\]]+\]\(#([^)]+)\)$/', $line, $m) === 1) {
                $toc[] = $m[1];
            }
        }

        self::assertNotEmpty($toc, 'the table of contents is missing');
        self::assertSame($anchors, $toc, $file . ': the table of contents is out of date');
    }

    #[DataProvider('readmes')]
    public function testReadmeDoesNotMentionTheOriginalProjectInternals(string $file): void
    {
        $text = (string) file_get_contents(dirname(__DIR__, 2) . '/' . $file);

        self::assertStringNotContainsString('ProjectOneXBot', $text);
    }

    /**
     * Every relative link in the Markdown documentation points to a file that exists and, when it carries
     * a fragment, to a heading that exists there.
     */
    public function testRelativeLinksResolve(): void
    {
        $root = dirname(__DIR__, 2);
        $files = array_merge(
            glob($root . '/*.md') ?: [],
            glob($root . '/docs/*.md') ?: [],
            glob($root . '/docs/en/*.md') ?: [],
        );
        self::assertNotEmpty($files);

        $problems = [];
        foreach ($files as $file) {
            $text = (string) file_get_contents($file);
            // Links inside fenced code blocks are examples, not links.
            $text = (string) preg_replace('/```.*?```/s', '', $text);
            preg_match_all('/\]\(([^)\s]+)\)/', $text, $m);
            foreach ($m[1] as $target) {
                if (preg_match('#^(https?:|mailto:)#', $target) === 1) {
                    continue;
                }
                [$path, $fragment] = array_pad(explode('#', $target, 2), 2, null);
                $resolved = $path === '' ? $file : realpath(dirname($file) . '/' . $path);
                if ($resolved === false || !file_exists($resolved)) {
                    $problems[] = substr($file, strlen($root) + 1) . ' -> ' . $target . ' (missing file)';
                    continue;
                }
                if ($fragment !== null && is_file($resolved) && !in_array($fragment, self::anchorsOf($resolved), true)) {
                    $problems[] = substr($file, strlen($root) + 1) . ' -> ' . $target . ' (missing heading)';
                }
            }
        }

        self::assertSame([], $problems);
    }

    /**
     * @return list<string> GitHub-style anchors of the headings of a Markdown file.
     */
    private static function anchorsOf(string $file): array
    {
        $anchors = [];
        $seen = [];
        $inFence = false;
        foreach (explode("\n", (string) file_get_contents($file)) as $line) {
            if (str_starts_with($line, '```')) {
                $inFence = !$inFence;
                continue;
            }
            if (!$inFence && preg_match('/^#{1,6} (.+)$/', $line, $m) === 1) {
                $slug = str_replace(' ', '-', (string) preg_replace('/[^\w\s\-]/u', '', mb_strtolower(trim($m[1]))));
                $n = $seen[$slug] ?? 0;
                $seen[$slug] = $n + 1;
                $anchors[] = $n === 0 ? $slug : $slug . '-' . $n;
            }
        }

        return $anchors;
    }
}
