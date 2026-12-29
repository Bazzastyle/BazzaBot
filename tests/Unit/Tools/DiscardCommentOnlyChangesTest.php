<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Unit\Tools;

use Bazzastyle\BazzaBot\Tests\Support\PhpBinary;
use PHPUnit\Framework\TestCase;

/**
 * tools/discard-comment-only-changes.php, run against a throwaway git repository.
 */
final class DiscardCommentOnlyChangesTest extends TestCase
{
    private string $repo;

    protected function setUp(): void
    {
        $this->repo = sys_get_temp_dir() . '/discard-test-' . bin2hex(random_bytes(4));
        mkdir($this->repo);
        $this->git('init -q');
        $this->git('config user.email t@example.com');
        $this->git('config user.name Test');
        file_put_contents($this->repo . '/a.php', "<?php\n/** Old wording. */\nfunction a(int \$x): int { return \$x; }\n");
        file_put_contents($this->repo . '/b.php', "<?php\n// note\nfunction b(): int { return 1; }\n");
        $this->git('add -A');
        $this->git('commit -q -m init');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->repo . '/*') ?: [] as $file) {
            unlink($file);
        }
        exec('rm -rf ' . escapeshellarg($this->repo . '/.git'));
        rmdir($this->repo);
    }

    public function testRevertsCommentOnlyChangesAndKeepsRealOnes(): void
    {
        // a.php: wording and whitespace only. b.php: the return value changes. c.php: a new file.
        file_put_contents($this->repo . '/a.php', "<?php\n\n/**\n * New wording, longer.\n */\nfunction a(int \$x): int\n{\n    return \$x;\n}\n");
        file_put_contents($this->repo . '/b.php', "<?php\n// note\nfunction b(): int { return 2; }\n");
        file_put_contents($this->repo . '/c.php', "<?php\n");

        $output = $this->runTool();

        self::assertStringContainsString('reverted: 1 file', $output);
        self::assertStringContainsString('kept: 1 file', $output);
        self::assertStringContainsString('kept: b.php', $output);
        self::assertSame("<?php\n/** Old wording. */\nfunction a(int \$x): int { return \$x; }\n", file_get_contents($this->repo . '/a.php'));
        self::assertStringContainsString('return 2', (string) file_get_contents($this->repo . '/b.php'));
        self::assertFileExists($this->repo . '/c.php');
    }

    public function testChangedTypeInSignatureCountsAsRealChange(): void
    {
        file_put_contents($this->repo . '/a.php', "<?php\n/** Old wording. */\nfunction a(string \$x): int { return \$x; }\n");

        self::assertStringContainsString('kept: a.php', $this->runTool());
        self::assertStringContainsString('string $x', (string) file_get_contents($this->repo . '/a.php'));
    }

    public function testNothingToDoWhenTreeIsClean(): void
    {
        self::assertStringContainsString('reverted: 0 file', $this->runTool());
    }

    private function runTool(): string
    {
        $script = dirname(__DIR__, 3) . '/tools/discard-comment-only-changes.php';
        $cmd = 'cd ' . escapeshellarg($this->repo) . ' && ' . escapeshellarg(PhpBinary::path()) . ' ' . escapeshellarg($script) . ' 2>&1';
        exec($cmd, $lines, $status);
        self::assertSame(0, $status, implode("\n", $lines));

        return implode("\n", $lines);
    }

    private function git(string $args): void
    {
        exec('cd ' . escapeshellarg($this->repo) . ' && git ' . $args . ' 2>&1', $out, $status);
        self::assertSame(0, $status, implode("\n", $out));
    }
}
