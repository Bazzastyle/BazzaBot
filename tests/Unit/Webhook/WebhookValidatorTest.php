<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Unit\Webhook;

use Bazzastyle\BazzaBot\Exception\WebhookValidationException;
use Bazzastyle\BazzaBot\Webhook\WebhookValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WebhookValidatorTest extends TestCase
{
    public function testSecretCheckIsSkippedWhenNoneConfigured(): void
    {
        (new WebhookValidator(null))->validateSecretToken(null);
        (new WebhookValidator(''))->validateSecretToken('anything');
        $this->addToAssertionCount(1);
    }

    public function testCorrectSecretPasses(): void
    {
        (new WebhookValidator('s3cret'))->validateSecretToken('s3cret');
        $this->addToAssertionCount(1);
    }

    #[DataProvider('badTokens')]
    public function testMissingOrWrongSecretIsRejected(?string $given): void
    {
        $this->expectException(WebhookValidationException::class);
        $this->expectExceptionMessage('Secret-Token');

        (new WebhookValidator('s3cret'))->validateSecretToken($given);
    }

    /** @return array<string, array{0: ?string}> */
    public static function badTokens(): array
    {
        return ['missing' => [null], 'empty' => [''], 'wrong' => ['nope']];
    }

    public function testIpAllowlistIsSkippedWhenNotEnforced(): void
    {
        (new WebhookValidator(null))->validateSourceIp('1.2.3.4');
        (new WebhookValidator(null))->validateSourceIp(null);
        $this->addToAssertionCount(1);
    }

    #[DataProvider('allowedIps')]
    public function testTelegramRangesAreAccepted(string $ip): void
    {
        (new WebhookValidator(null, true))->validateSourceIp($ip);
        $this->addToAssertionCount(1);
    }

    /** @return array<string, array{0: string}> */
    public static function allowedIps(): array
    {
        return [
            'first of /20' => ['149.154.160.0'],
            'last of /20' => ['149.154.175.255'],
            'first of /22' => ['91.108.4.0'],
            'last of /22' => ['91.108.7.255'],
        ];
    }

    #[DataProvider('blockedIps')]
    public function testOtherAddressesAreRejected(string $ip): void
    {
        $this->expectException(WebhookValidationException::class);
        $this->expectExceptionMessage('allowlist');

        (new WebhookValidator(null, true))->validateSourceIp($ip);
    }

    /** @return array<string, array{0: string}> */
    public static function blockedIps(): array
    {
        return [
            'random' => ['8.8.8.8'],
            'just after /20' => ['149.154.176.0'],
            'just before /22' => ['91.108.3.255'],
            'not an ip' => ['not-an-ip'],
            'ipv6' => ['2001:db8::1'],
        ];
    }

    public function testUnknownSourceIpIsRejectedWhenEnforced(): void
    {
        $this->expectException(WebhookValidationException::class);
        $this->expectExceptionMessage('could not be determined');

        (new WebhookValidator(null, true))->validateSourceIp(null);
    }
}
