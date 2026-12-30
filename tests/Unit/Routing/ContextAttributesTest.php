<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Unit\Routing;

use Bazzastyle\BazzaBot\Http\TelegramClient;
use Bazzastyle\BazzaBot\RateLimit\TelegramRateLimiter;
use Bazzastyle\BazzaBot\Routing\Context;
use Bazzastyle\BazzaBot\Update\Update;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class ContextAttributesTest extends TestCase
{
    public function testHasTellsAnAttributeThatWasSetEvenIfItIsNull(): void
    {
        $context = new Context(
            Update::fromJson((string) file_get_contents(__DIR__ . '/../../Fixtures/update-message.json')),
            new TelegramClient('test-token', new TelegramRateLimiter(), new NullLogger()),
            new NullLogger(),
        );

        self::assertFalse($context->has('user'));

        $context->set('user', null);
        $context->set('role', 'admin');

        self::assertTrue($context->has('user'), 'set to null is still set');
        self::assertSame('default', $context->get('user', 'default'), 'get() returns the default for a null value; has() is the way to tell');
        self::assertTrue($context->has('role'));
        self::assertSame('default', $context->get('missing', 'default'));
    }
}
