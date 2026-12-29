<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Unit\Routing;

use Bazzastyle\BazzaBot\Routing\{Context, MiddlewareInterface, Router};
use Bazzastyle\BazzaBot\Testing\FakeTelegram;
use Bazzastyle\BazzaBot\Update\UpdateType;
use PHPUnit\Framework\TestCase;

/** Context::command() follows the Router's prefixes; listen() lets several modules observe one update type. */
final class RouterCommandContextTest extends TestCase
{
    public function testCommandFollowsTheConfiguredPrefixes(): void
    {
        $router = new Router(['/', '.', '#']);
        $seen = [];
        $router->command('ban', static function (Context $c, string $args) use (&$seen): void {
            $seen[] = [$c->command(), $c->commandArguments(), $c->commandPrefix(), $args];
        });
        $telegram = FakeTelegram::create();

        $telegram->dispatch($router, $this->message('/ban user1'));
        $telegram->dispatch($router, $this->message('.BAN  user2 now '));
        $telegram->dispatch($router, $this->message('#ban'));

        self::assertSame([
            ['ban', 'user1', '/', 'user1'],
            ['ban', 'user2 now', '.', 'user2 now'],
            ['ban', '', '#', ''],
        ], $seen);
    }

    public function testTheBotNameAfterTheCommandIsIgnored(): void
    {
        $router = new Router();
        $context = FakeTelegram::create()->dispatch($router, $this->message('/start@MyBot hello'));

        self::assertSame('start', $context->command());
        self::assertSame('hello', $context->commandArguments());
    }

    public function testTextThatIsNotACommandForThisRouterHasNone(): void
    {
        $router = new Router(['.']);
        $telegram = FakeTelegram::create();

        // "/" is a command for Telegram, but this Router only routes on ".".
        $slash = $telegram->dispatch($router, $this->message('/start'));
        $plain = $telegram->dispatch($router, $this->message('hello there'));

        self::assertNull($slash->command(), 'the Router would not route it, so the Context does not call it a command');
        self::assertNull($slash->commandArguments());
        self::assertNull($slash->commandPrefix());
        self::assertNull($plain->command());
    }

    public function testMiddlewareSeesTheCommandBeforeRouting(): void
    {
        $router = new Router(['.']);
        $seenByMiddleware = null;
        $router->middleware(new class ($seenByMiddleware) implements MiddlewareInterface {
            public function __construct(private ?string &$seen)
            {
            }

            public function process(Context $context, callable $next): void
            {
                $this->seen = $context->command();
                $next($context);
            }
        });
        $router->command('ban', static function (): void {
        });

        FakeTelegram::create()->dispatch($router, $this->message('.ban x'));

        self::assertSame('ban', $seenByMiddleware);
    }

    public function testWithoutARouterItFallsBackToTelegramsOwnCommand(): void
    {
        $telegram = FakeTelegram::create();

        $slash = $telegram->context($this->message('/start now'));
        $dot = $telegram->context($this->message('.start now'));

        self::assertSame('start', $slash->command());
        self::assertSame('now', $slash->commandArguments());
        self::assertNull($slash->commandPrefix(), 'no Router matched it');
        self::assertNull($dot->command());
        self::assertNull($dot->commandArguments());
    }

    public function testCaptionsCountAsCommandText(): void
    {
        $router = new Router();
        $context = FakeTelegram::create()->dispatch($router, [
            'update_id' => 1,
            'message' => ['message_id' => 1, 'date' => 1, 'chat' => ['id' => 7, 'type' => 'private'], 'caption' => '/photo vacation', 'photo' => []],
        ]);

        self::assertSame('photo', $context->command());
        self::assertSame('vacation', $context->commandArguments());
    }

    // -- listen() --------------------------------------------------------------

    public function testEveryListenerOfATypeRunsInOrderAndRoutingStillHappens(): void
    {
        $order = [];
        $router = (new Router())
            ->listen(UpdateType::Message, static function () use (&$order): void {
                $order[] = 'stats';
            })
            ->listen(UpdateType::Message, static function () use (&$order): void {
                $order[] = 'audit';
            })
            ->command('start', static function () use (&$order): void {
                $order[] = 'start-handler';
            });

        FakeTelegram::create()->dispatch($router, $this->message('/start'));

        self::assertSame(['stats', 'audit', 'start-handler'], $order);
    }

    public function testAListenerCanStopThePropagation(): void
    {
        $order = [];
        $router = (new Router())
            ->listen(UpdateType::Message, static function (Context $c) use (&$order): void {
                $order[] = 'gate';
                $c->stopPropagation();
            })
            ->listen(UpdateType::Message, static function () use (&$order): void {
                $order[] = 'never';
            })
            ->command('start', static function () use (&$order): void {
                $order[] = 'never-either';
            });

        FakeTelegram::create()->dispatch($router, $this->message('/start'));

        self::assertSame(['gate'], $order);
    }

    public function testListenersOnlyHearTheirOwnType(): void
    {
        $heard = 0;
        $router = (new Router())->listen(UpdateType::CallbackQuery, static function () use (&$heard): void {
            $heard++;
        });
        $telegram = FakeTelegram::create();

        $telegram->dispatch($router, $this->message('hi'));
        self::assertSame(0, $heard);

        $telegram->dispatch($router, [
            'update_id' => 2,
            'callback_query' => ['id' => 'c', 'data' => 'x', 'from' => ['id' => 1, 'is_bot' => false, 'first_name' => 'A'], 'chat_instance' => 'i'],
        ]);
        self::assertSame(1, $heard);
    }

    public function testListenersAndOnUpdateTypeCoexist(): void
    {
        $order = [];
        $router = (new Router())
            ->listen(UpdateType::Message, static function () use (&$order): void {
                $order[] = 'listener';
            })
            ->onUpdateType(UpdateType::Message, static function () use (&$order): void {
                $order[] = 'exclusive';
            });

        FakeTelegram::create()->dispatch($router, $this->message('hi'));

        self::assertSame(['listener', 'exclusive'], $order);
    }

    /** @return array<string, mixed> */
    private function message(string $text): array
    {
        return [
            'update_id' => 1,
            'message' => ['message_id' => 1, 'date' => 1, 'chat' => ['id' => 7, 'type' => 'private'], 'text' => $text],
        ];
    }
}
