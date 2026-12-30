<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Unit\Config;

use Bazzastyle\BazzaBot\Config\Config;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    private const VAR = 'BAZZABOT_TEST_CONFIG_VAR';

    protected function tearDown(): void
    {
        putenv(self::VAR);
    }

    public function testARealEnvironmentVariableWinsOverTheFileAndCountsAsDefined(): void
    {
        $config = new Config([self::VAR => 'from-file', 'ONLY_FILE' => 'f']);

        self::assertSame('from-file', $config->get(self::VAR));

        putenv(self::VAR . '=from-env');

        self::assertSame('from-env', $config->get(self::VAR));
        self::assertTrue($config->has(self::VAR));
    }

    public function testHasSeesTheFileAndTheEnvironmentButNotWhatIsMissing(): void
    {
        $config = new Config(['ONLY_FILE' => '']);

        self::assertTrue($config->has('ONLY_FILE'), 'an empty value is still defined');
        self::assertFalse($config->has(self::VAR));

        putenv(self::VAR . '=1');

        self::assertTrue($config->has(self::VAR), 'defined by the environment alone');
        self::assertSame('fallback', $config->get('MISSING_EVERYWHERE', 'fallback'));
    }
}
