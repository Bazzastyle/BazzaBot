<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The Italian and English documentation are written by hand, so they can drift apart. This test cannot judge a
 * translation, but it catches the usual ways a page falls behind: a section, table, list item, code block or link
 * added to one language only. Everything it compares is language-independent: heading levels, code block languages
 * and code (without comments and string literals), table sizes, list items per section, link targets, versions.
 */
final class DocsParityTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../';

    /** @return array<string, array{0: string, 1: string}> Italian file => English file, relative to the root. */
    public static function pairs(): array
    {
        $pairs = [
            'README' => ['README.md', 'README.en.md'],
            'CHANGELOG' => ['CHANGELOG.md', 'CHANGELOG.en.md'],
            'VERSIONING' => ['VERSIONING.md', 'VERSIONING.en.md'],
        ];
        foreach (glob(self::ROOT . 'docs/*.md') ?: [] as $file) {
            $name = basename($file);
            $pairs['docs/' . $name] = ['docs/' . $name, 'docs/en/' . $name];
        }

        return $pairs;
    }

    public function testEveryItalianPageHasAnEnglishOneAndViceVersa(): void
    {
        $italian = array_map('basename', glob(self::ROOT . 'docs/*.md') ?: []);
        $english = array_map('basename', glob(self::ROOT . 'docs/en/*.md') ?: []);
        sort($italian);
        sort($english);

        self::assertSame($italian, $english, 'docs/ and docs/en/ must hold the same pages');
    }

    #[DataProvider('pairs')]
    public function testSectionsHaveTheSameStructure(string $it, string $en): void
    {
        [$a, $b] = [$this->parse($it), $this->parse($en)];

        self::assertSame(
            array_map(static fn(array $s): int => $s['level'], $a['sections']),
            array_map(static fn(array $s): int => $s['level'], $b['sections']),
            $it . ' and ' . $en . ' have different headings (level or number): a section exists in one language only',
        );
    }

    #[DataProvider('pairs')]
    public function testSectionsHaveTheSameListsAndTables(string $it, string $en): void
    {
        [$a, $b] = [$this->parse($it), $this->parse($en)];

        foreach ($a['sections'] as $i => $section) {
            $other = $b['sections'][$i] ?? null;
            if ($other === null) {
                self::fail($en . ' ends before the section "' . $section['title'] . '"');
            }
            self::assertSame(
                [$section['items'], $section['tables']],
                [$other['items'], $other['tables']],
                sprintf('section "%s" (%s) / "%s" (%s): list items or tables differ', $section['title'], $it, $other['title'], $en),
            );
        }
    }

    #[DataProvider('pairs')]
    public function testCodeBlocksMatchOnceCommentsAndStringsAreIgnored(string $it, string $en): void
    {
        [$a, $b] = [$this->parse($it), $this->parse($en)];

        self::assertSame(
            array_map(static fn(array $c): string => $c['lang'], $a['code']),
            array_map(static fn(array $c): string => $c['lang'], $b['code']),
            $it . ' and ' . $en . ' have different code blocks (number or language)',
        );
        foreach ($a['code'] as $i => $block) {
            self::assertSame(
                $this->skeleton($block['lang'], $block['body']),
                $this->skeleton($b['code'][$i]['lang'], $b['code'][$i]['body']),
                sprintf('code block %d (%s) differs between %s and %s beyond comments and strings', $i + 1, $block['lang'], $it, $en),
            );
        }
    }

    #[DataProvider('pairs')]
    public function testLinksPointToTheSameTargets(string $it, string $en): void
    {
        $a = $this->targets($it);
        $b = $this->targets($en);

        self::assertSame($a, $b, $it . ' and ' . $en . ' link to different targets');
    }

    public function testChangelogVersionsAndDatesAreIdentical(): void
    {
        $versions = static fn(string $file): array => preg_match_all(
            '/^## \[(\d[^\]]*)\](?: - (\S+))?/m',
            (string) file_get_contents(self::ROOT . $file),
            $m,
            PREG_SET_ORDER,
        ) !== false ? array_map(static fn(array $x): string => $x[1] . ' ' . ($x[2] ?? ''), $m) : [];

        self::assertSame($versions('CHANGELOG.md'), $versions('CHANGELOG.en.md'));
        self::assertNotEmpty($versions('CHANGELOG.md'));
    }

    /**
     * @return array{sections: list<array{level: int, title: string, items: int, tables: list<string>}>, code: list<array{lang: string, body: string}>}
     */
    private function parse(string $relative): array
    {
        $lines = explode("\n", (string) file_get_contents(self::ROOT . $relative));
        $sections = [];
        $code = [];
        $fence = null;
        $tableRows = null;
        $current = -1;

        foreach ($lines as $line) {
            if (preg_match('/^```(\w*)/', $line, $m) === 1) {
                if ($fence === null) {
                    $fence = ['lang' => $m[1], 'body' => ''];
                } else {
                    $code[] = $fence;
                    $fence = null;
                }
                continue;
            }
            if ($fence !== null) {
                $fence['body'] .= $line . "\n";
                continue;
            }

            if (preg_match('/^(#{1,6}) (.+)$/', $line, $m) === 1) {
                $sections[] = ['level' => strlen($m[1]), 'title' => trim($m[2]), 'items' => 0, 'tables' => []];
                $current++;
                $tableRows = null;
                continue;
            }
            if ($current < 0) {
                continue;
            }
            if (preg_match('/^(\s*)([-*]|\d+\.) /', $line) === 1) {
                $sections[$current]['items']++;
            }
            if (str_starts_with(ltrim($line), '|')) {
                $cols = substr_count((string) preg_replace('/\\\\\|/', '', $line), '|');
                $rows = $tableRows === null ? 1 : $tableRows + 1;
                $tableRows = $rows;
                $index = $tableRows === 1 ? count($sections[$current]['tables']) : count($sections[$current]['tables']) - 1;
                $sections[$current]['tables'][$index] = $rows . 'x' . $cols;
            } else {
                $tableRows = null;
            }
        }

        return ['sections' => $sections, 'code' => $code];
    }

    /**
     * The shape of a code block: for PHP its tokens without comments, whitespace and string contents; for anything
     * else its non-blank lines without comments, with quoted text blanked.
     */
    private function skeleton(string $lang, string $body): string
    {
        if ($lang === 'php') {
            $out = [];
            foreach (token_get_all("<?php\n" . $body) as $token) {
                if (!is_array($token)) {
                    $out[] = $token;
                    continue;
                }
                $out[] = match ($token[0]) {
                    T_COMMENT, T_DOC_COMMENT, T_WHITESPACE, T_OPEN_TAG => '',
                    T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE => '"s"',
                    default => $token[1],
                };
            }

            return implode(' ', array_filter($out, static fn(string $t): bool => $t !== ''));
        }

        $lines = [];
        foreach (explode("\n", $body) as $line) {
            $line = (string) preg_replace('/(^|\s)#.*$/', '', $line);
            $line = (string) preg_replace('/<[^>]*>/', '<x>', $line);
            $line = trim((string) preg_replace('/"[^"]*"|\'[^\']*\'/', '"s"', $line));
            if ($line !== '') {
                $lines[] = $line;
            }
        }

        return implode("\n", $lines);
    }

    /** @return list<string> Link targets (files and URLs, without anchors or language), sorted. */
    private function targets(string $relative): array
    {
        $text = (string) file_get_contents(self::ROOT . $relative);
        $text = (string) preg_replace('/^```.*?^```/ms', '', $text);
        $found = [];
        preg_match_all('/\]\(([^)\s]+)\)/', $text, $m);
        foreach ($m[1] as $target) {
            $target = explode('#', $target)[0];
            if ($target === '') {
                continue;
            }
            if (!str_contains($target, '://')) {
                $target = $this->resolve(dirname($relative), $target);
                $target = str_replace(['docs/en/', '.en.md'], ['docs/', '.md'], $target);
            } else {
                $target = (string) preg_replace('#/(?:lang/)?(?:it|en)/#', '/', $target);
            }
            $found[] = $target;
        }
        sort($found);

        return $found;
    }

    private function resolve(string $dir, string $target): string
    {
        $parts = [];
        foreach (explode('/', $dir . '/' . $target) as $part) {
            if ($part === '..') {
                array_pop($parts);
            } elseif ($part !== '.' && $part !== '') {
                $parts[] = $part;
            }
        }

        return implode('/', $parts);
    }
}
