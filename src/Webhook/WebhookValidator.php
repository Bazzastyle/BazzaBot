<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Webhook;

use Bazzastyle\BazzaBot\Exception\WebhookValidationException;

/**
 * Validates an incoming webhook request. The secret token check
 * (hash_equals, constant-time) is the primary defense and is always
 * performed. The IP allowlist is optional and off by default: the caller
 * must resolve the real source IP itself (never trust a spoofable header
 * like X-Forwarded-For without knowing the deployment's proxy topology).
 */
final class WebhookValidator
{
    /** Official Telegram webhook source ranges (IPv4 only, per Telegram docs). */
    private const TELEGRAM_CIDR_RANGES = ['149.154.160.0/20', '91.108.4.0/22'];

    /**
     * @param string|null $expectedSecretToken Expected secret; null or empty disables the check.
     * @param bool $enforceIpAllowlist Require the source IP to be in Telegram's ranges.
     */
    public function __construct(
        private readonly ?string $expectedSecretToken,
        private readonly bool $enforceIpAllowlist = false,
    ) {
    }

    /**
     * Checks the secret token with a constant-time comparison.
     *
     * @param string|null $providedToken Value of the X-Telegram-Bot-Api-Secret-Token header, or null if absent.
     * @throws WebhookValidationException If the token is missing or wrong.
     */
    public function validateSecretToken(?string $providedToken): void
    {
        if ($this->expectedSecretToken === null || $this->expectedSecretToken === '') {
            return;
        }

        if ($providedToken === null || !hash_equals($this->expectedSecretToken, $providedToken)) {
            throw new WebhookValidationException('Invalid or missing X-Telegram-Bot-Api-Secret-Token header');
        }
    }

    /**
     * Checks the source IP against Telegram's official IPv4 ranges, when enforcement is on.
     *
     * @param string|null $remoteIp Source IP of the request, or null if unknown.
     * @throws WebhookValidationException If the IP is unknown or outside the ranges.
     */
    public function validateSourceIp(?string $remoteIp): void
    {
        if (!$this->enforceIpAllowlist) {
            return;
        }

        if ($remoteIp === null) {
            throw new WebhookValidationException('Source IP could not be determined for the allowlist check');
        }

        foreach (self::TELEGRAM_CIDR_RANGES as $cidr) {
            if ($this->ipInRange($remoteIp, $cidr)) {
                return;
            }
        }

        throw new WebhookValidationException(sprintf('Source IP %s is not in the Telegram allowlist', $remoteIp));
    }

    /**
     * Tells whether an IPv4 address belongs to a CIDR range; invalid addresses return false.
     *
     * @param string $ip IPv4 address to test.
     * @param string $cidr Range in CIDR notation, e.g. "149.154.160.0/20".
     * @return bool True if the address is inside the range.
     */
    private function ipInRange(string $ip, string $cidr): bool
    {
        [$subnet, $bits] = explode('/', $cidr);
        $ipLong = ip2long($ip);
        $subnetLong = ip2long($subnet);

        if ($ipLong === false || $subnetLong === false) {
            return false;
        }

        $mask = -1 << (32 - (int) $bits);

        return ($ipLong & $mask) === ($subnetLong & $mask);
    }
}
