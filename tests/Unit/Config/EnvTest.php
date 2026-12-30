<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Unit\Config;

use Bazzastyle\BazzaBot\Config\Env;
use PHPUnit\Framework\TestCase;

final class EnvTest extends TestCase
{
    public function testParsesBasicKeyValuePairs(): void
    {
        $path = $this->writeTempEnv("FOO=bar\nBAZ=qux\n");

        $values = Env::load($path);

        self::assertSame('bar', $values['FOO']);
        self::assertSame('qux', $values['BAZ']);
    }

    public function testHandlesQuotingCommentsAndBlankValues(): void
    {
        $content = "# leading comment\n"
            . "NAME=\"Mario Rossi\"\n"
            . "TOKEN='abc123'\n"
            . "EMPTY=\n"
            . "\n"
            . "GREETING=Hello # trailing comment\n";

        $values = Env::load($this->writeTempEnv($content));

        self::assertSame('Mario Rossi', $values['NAME']);
        self::assertSame('abc123', $values['TOKEN']);
        self::assertSame('', $values['EMPTY']);
        self::assertSame('Hello', $values['GREETING']);
        self::assertArrayNotHasKey('# leading comment', $values);
    }

    public function testMissingFileThrows(): void
    {
        $this->expectException(\Bazzastyle\BazzaBot\Exception\ConfigException::class);
        Env::load('/nonexistent/path/.env');
    }

    public function testSkipsCommentsLinesWithoutAssignmentAndInvalidKeys(): void
    {
        $path = $this->writeTempEnv("# c\nNOEQUALS\n1BAD=x\n=x\nGOOD=1 # inline\nQ=\"a\\nb\"\nS='raw # kept'\n");

        self::assertSame(['GOOD' => '1', 'Q' => "a\nb", 'S' => 'raw # kept'], Env::load($path));
        unlink($path);
    }

    public function testPutIntoEnvironmentRespectsOverwriteFlag(): void
    {
        $key = 'BZB_ENV_TEST_' . bin2hex(random_bytes(3));

        Env::putIntoEnvironment([$key => 'first']);
        self::assertSame('first', getenv($key));

        Env::putIntoEnvironment([$key => 'second']);
        self::assertSame('first', getenv($key));

        Env::putIntoEnvironment([$key => 'third'], true);
        self::assertSame('third', getenv($key));
        self::assertSame('third', $_ENV[$key]);

        putenv($key);
        unset($_ENV[$key]);
    }

    private function writeTempEnv(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'tgfw_env_test_');
        file_put_contents($path, $content);

        return $path;
    }

    public function testMissingFileIsReportedWithItsPath(): void
    {
        $this->expectException(\Bazzastyle\BazzaBot\Exception\ConfigException::class);
        $this->expectExceptionMessage('Env file not found or not readable: /nonexistent/path/.env');

        Env::load('/nonexistent/path/.env');
    }

    public function testACommentThatContainsAnAssignmentIsNotAVariable(): void
    {
        $path = $this->writeTempEnv("# OLD_KEY=old\n  # INDENTED=x\nNEW_KEY=new\n");

        self::assertSame(['NEW_KEY' => 'new'], Env::load($path));
        unlink($path);
    }

    public function testTheSpacesBeforeAnInlineCommentAreNotPartOfTheValue(): void
    {
        $path = $this->writeTempEnv("KEY=value     # why\n");

        self::assertSame(['KEY' => 'value'], Env::load($path));
        unlink($path);
    }

    public function testAVariableAlreadyInTheEnvArrayIsLeftAloneAndTheNextOnesAreStillExported(): void
    {
        $existing = 'BZB_ENV_ARR_' . bin2hex(random_bytes(3));
        $fresh = 'BZB_ENV_NEW_' . bin2hex(random_bytes(3));
        $_ENV[$existing] = 'kept'; // defined only in $_ENV, not through getenv()

        Env::putIntoEnvironment([$existing => 'replaced', $fresh => 'added']);

        self::assertSame('kept', $_ENV[$existing]);
        self::assertSame('added', $_ENV[$fresh]);
        self::assertSame('added', getenv($fresh));

        putenv($fresh);
        unset($_ENV[$existing], $_ENV[$fresh]);
    }
}
