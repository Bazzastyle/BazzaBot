<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Unit;

use Bazzastyle\BazzaBot\Http\GeneratedMethods;
use PHPUnit\Framework\TestCase;

/**
 * Generated methods follow the order of the Telegram spec, which changes between Bot API versions
 * (10.5.0 made chat_id optional and moved it behind text). Code that passes their arguments by
 * position breaks silently on such a change; code that names them does not.
 *
 * This test keeps the framework's own code, the examples and the README snippets (the code people
 * copy) free of positional calls to generated methods.
 */
final class NamedArgumentsHygieneTest extends TestCase
{
    public function testGeneratedMethodsAreNeverCalledByPositionInCodeExamplesOrReadme(): void
    {
        $root = dirname(__DIR__, 2);
        $methods = array_map(
            static fn (\ReflectionMethod $m): string => $m->getName(),
            (new \ReflectionClass(GeneratedMethods::class))->getMethods(\ReflectionMethod::IS_PUBLIC),
        );

        $sources = [];
        foreach (['src', 'examples', 'tools'] as $dir) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                $path = $file->getPathname();
                if ($file->getExtension() === 'php' && !str_contains($path, '/src/Types/') && !str_ends_with($path, 'GeneratedMethods.php')) {
                    $sources[substr($path, strlen($root) + 1)] = (string) file_get_contents($path);
                }
            }
        }

        $docs = array_merge(['README.md', 'README.en.md'], array_map(
            static fn (string $path): string => substr($path, strlen($root) + 1),
            glob($root . '/docs/*.md') ?: [],
        ), array_map(
            static fn (string $path): string => substr($path, strlen($root) + 1),
            glob($root . '/docs/en/*.md') ?: [],
        ));
        foreach ($docs as $doc) {
            preg_match_all('/```php\n(.*?)```/s', (string) file_get_contents($root . '/' . $doc), $blocks);
            foreach ($blocks[1] as $i => $block) {
                $sources[$doc . ' (php block ' . ($i + 1) . ')'] = $block;
            }
        }

        $violations = [];
        foreach ($sources as $name => $code) {
            foreach ($this->positionalCalls($code, $methods) as [$method, $line]) {
                $violations[] = sprintf('%s:%d  %s() is called with positional arguments', $name, $line, $method);
            }
        }

        self::assertSame([], $violations, "Use named arguments, e.g. sendMessage(chat_id: \$id, text: '...').");
    }

    /**
     * Finds calls to the given methods that pass at least one positional argument.
     *
     * @param array<int, string> $methods
     * @return array<int, array{0: string, 1: int}> [method name, line]
     */
    private function positionalCalls(string $code, array $methods): array
    {
        $found = [];
        $pattern = '/(?:->|::)(' . implode('|', array_map('preg_quote', $methods)) . ')\s*\(/';
        preg_match_all($pattern, $code, $matches, PREG_OFFSET_CAPTURE);

        foreach ($matches[1] as $i => [$method, $offset]) {
            $start = $matches[0][$i][1] + strlen($matches[0][$i][0]);
            foreach ($this->arguments($code, $start) as $argument) {
                $isNamed = preg_match('/^[A-Za-z_]\w*\s*:(?!:)/', $argument) === 1;
                if (!$isNamed && !str_starts_with($argument, '...')) {
                    $found[] = [$method, substr_count($code, "\n", 0, $offset) + 1];
                    break;
                }
            }
        }

        return $found;
    }

    /**
     * Splits the argument list that starts at $offset (just after the opening parenthesis).
     *
     * @return array<int, string>
     */
    private function arguments(string $code, int $offset): array
    {
        $arguments = [];
        $current = '';
        $depth = 1;
        $quote = null;

        for ($i = $offset, $n = strlen($code); $i < $n; $i++) {
            $char = $code[$i];

            if ($quote !== null) {
                $current .= $char;
                if ($char === '\\') {
                    $current .= $code[++$i] ?? '';
                } elseif ($char === $quote) {
                    $quote = null;
                }
                continue;
            }

            if ($char === '"' || $char === "'") {
                $quote = $char;
            } elseif (str_contains('([{', $char)) {
                $depth++;
            } elseif (str_contains(')]}', $char)) {
                if (--$depth === 0) {
                    break;
                }
            } elseif ($char === ',' && $depth === 1) {
                $arguments[] = trim($current);
                $current = '';
                continue;
            }

            $current .= $char;
        }

        if (trim($current) !== '') {
            $arguments[] = trim($current);
        }

        return $arguments;
    }
}
