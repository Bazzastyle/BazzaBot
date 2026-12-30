<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Unit\Routing;

use Bazzastyle\BazzaBot\Http\TelegramClient;
use Bazzastyle\BazzaBot\RateLimit\TelegramRateLimiter;
use Bazzastyle\BazzaBot\Routing\{Context, Router};
use Bazzastyle\BazzaBot\Update\Update;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The last two links of the resolution order described in docs/routing.md: onText() and fallback().
 */
final class RouterFallbackTest extends TestCase
{
    public function testFallbackReceivesWhatNothingElseHandled(): void
    {
        $seen = [];
        $router = (new Router())->fallback(static function (Context $c) use (&$seen): void {
            $seen[] = 'fallback';
        });

        $router->dispatch($this->context($this->textUpdate('just words')));

        self::assertSame(['fallback'], $seen);
    }

    public function testFallbackIsNotCalledWhenAHandlerMatched(): void
    {
        $seen = [];
        $router = (new Router())
            ->command('start', static function (Context $c) use (&$seen): void {
                $seen[] = 'command';
            })
            ->fallback(static function (Context $c) use (&$seen): void {
                $seen[] = 'fallback';
            });

        $router->dispatch($this->context($this->textUpdate('/start')));

        self::assertSame(['command'], $seen);
    }

    public function testOnTextHandlesPlainTextBeforeTheFallback(): void
    {
        $seen = [];
        $router = (new Router())
            ->onText(static function (Context $c) use (&$seen): void {
                $seen[] = 'text:' . $c->update->getText();
            })
            ->fallback(static function (Context $c) use (&$seen): void {
                $seen[] = 'fallback';
            });

        $router->dispatch($this->context($this->textUpdate('hello')));

        self::assertSame(['text:hello'], $seen);
    }

    public function testACommandWithoutAHandlerFallsThroughToOnText(): void
    {
        $seen = [];
        $router = (new Router())->onText(static function (Context $c) use (&$seen): void {
            $seen[] = 'text';
        });

        $router->dispatch($this->context($this->textUpdate('/unknown')));

        self::assertSame(['text'], $seen);
    }

    public function testOnTextDoesNotSeeUpdatesWithoutText(): void
    {
        $seen = [];
        $router = (new Router())
            ->onText(static function (Context $c) use (&$seen): void {
                $seen[] = 'text';
            })
            ->fallback(static function (Context $c) use (&$seen): void {
                $seen[] = 'fallback';
            });

        $router->dispatch($this->context(Update::fromJson((string) json_encode([
            'update_id' => 1,
            'message' => ['message_id' => 1, 'date' => 0, 'chat' => ['id' => 1, 'type' => 'private'], 'location' => ['latitude' => 1.0, 'longitude' => 2.0]],
        ]))));

        self::assertSame(['fallback'], $seen);
    }

    public function testNothingHappensWithoutAnyHandler(): void
    {
        $router = new Router();

        $router->dispatch($this->context($this->textUpdate('hello')));

        $this->expectNotToPerformAssertions();
    }

    public function testEmptyPrefixListFallsBackToTheSlash(): void
    {
        $seen = [];
        $router = (new Router([]))->command('go', static function (Context $c, string $args) use (&$seen): void {
            $seen[] = $args;
        });
        $blank = (new Router(['']))->command('go', static function (Context $c, string $args) use (&$seen): void {
            $seen[] = 'blank:' . $args;
        });

        $router->dispatch($this->context($this->textUpdate('/go now')));
        $blank->dispatch($this->context($this->textUpdate('/go now')));

        self::assertSame(['now', 'blank:now'], $seen);
    }

    private function textUpdate(string $text): Update
    {
        return Update::fromJson((string) json_encode([
            'update_id' => 1,
            'message' => [
                'message_id' => 1,
                'date' => 0,
                'chat' => ['id' => 111, 'type' => 'private'],
                'from' => ['id' => 111, 'is_bot' => false, 'first_name' => 'T'],
                'text' => $text,
            ],
        ]));
    }

    private function context(Update $update): Context
    {
        return new Context($update, new TelegramClient('test-token', new TelegramRateLimiter(), new NullLogger()), new NullLogger());
    }
}
