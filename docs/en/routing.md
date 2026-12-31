[← README](../../README.en.md) · [🇮🇹 Italiano](../routing.md) · 🇬🇧 English

# Routing and handlers

The `Router` sends every `Update` to **a single** handler (first match wins), after running the middleware pipeline. Handlers are callables that receive a `Context`.

## Resolution order

For every update, after the middleware, the `Router` tries in order:

1. **Listeners** for the update type (`listen()`): all of them run, in registration order; if one calls `$context->stopPropagation()` the rest (routing included) is skipped.
2. **Commands** (`command()`), with the configured prefixes.
3. **Exact callbacks** (`callback()`), then **pattern callbacks** (`callbackPattern()`, `fnmatch`), only for `callback_query`.
4. **Update-type handler** (`onUpdateType()`), any type, including `message`/`callback_query`.
5. **Text** (`onText()`): text messages nobody handled.
6. **Fallback** (`fallback()`): last resort.

```php
use Bazzastyle\BazzaBot\Routing\Context;
use Bazzastyle\BazzaBot\Update\UpdateType;

$bot->router
    ->command('start', fn (Context $c) => $c->client->sendMessage(chat_id: $c->update->getChatId(), text: 'Welcome!'))
    ->callback('menu:main', $mainMenuHandler)
    ->callbackPattern('menu:*', $menuHandler)
    ->onUpdateType(UpdateType::Poll, $pollHandler)
    ->onText(fn (Context $c) => $c->client->sendMessage(chat_id: $c->update->getChatId(), text: 'I did not get that.'))
    ->fallback(fn (Context $c) => $c->logger->debug('unhandled update'));
```

All registration methods return `static`, so they can be chained.

## Commands and custom prefixes

By default the `Router` recognizes commands with `/` (the standard Telegram convention), but the prefix is configurable through `COMMAND_PREFIXES` in `.env` (comma-separated list: `COMMAND_PREFIXES=/,.,#`). With several prefixes, `/ban`, `.ban` and `#ban` all trigger the same handler: register it once, **without** the symbol.

```php
$bot->router->command('ban', function (Context $context, string $args): void {
    // $args is the raw text after the command name, in full:
    //   "/ban @mario spam in the group"  -> $args = "@mario spam in the group"
    //   ".ban @mario"                    -> $args = "@mario"
    //   "/ban" (no arguments)            -> $args = ""
    // Splitting a username from a reason is up to the handler:
    [$target, $reason] = array_pad(explode(' ', $args, 2), 2, null);
});
```

If you assemble the `Router` by hand (without `Bot::fromEnvFile()`), pass the prefixes to the constructor: `new Router(['/', '.', '#'])` (default `['/']`).

The command name is case-insensitive and a trailing `@botname` is ignored (`/start@MyBot` → `start`).

> **Note:** if a prefix is `#` and the `.env` has a space before it (`COMMAND_PREFIXES=/, ., #`) the parser reads `#` as the start of a comment and truncates the value. Write `COMMAND_PREFIXES=/,.,#` or `COMMAND_PREFIXES="/, ., #"`.

### The command as seen by middleware and handlers

`Update::getCommand()` only knows the Telegram convention (`/command`). What the `Router` actually routes, with the prefixes from `COMMAND_PREFIXES`, is exposed by the `Context`, already available to middleware (it is computed before the pipeline):

```php
$context->command();           // "ban"  for "/ban x", ".ban x" and "#BAN x" (lowercase, no prefix, no @bot)
$context->commandArguments();  // "x"    ("" if there are no arguments, null if it is not a command)
$context->commandPrefix();     // "/", "." or "#": which prefix introduced it
```

A text that is not a command for the `Router` (for example `/start` when the only prefix is `.`) gives `null`.

## Inline button callbacks

```php
use Bazzastyle\BazzaBot\Types\{InlineKeyboardButton, InlineKeyboardMarkup};

$bot->router->command('menu', function (Context $c): void {
    $markup = new InlineKeyboardMarkup(inline_keyboard: [
        [new InlineKeyboardButton(text: 'Option A', callback_data: 'menu:a')],
        [new InlineKeyboardButton(text: 'Option B', callback_data: 'menu:b')],
    ]);
    $c->client->sendMessage(chat_id: $c->update->getChatId(), text: 'Pick an option:', reply_markup: $markup);
});

$bot->router->callbackPattern('menu:*', function (Context $c): void {
    $data = $c->update->getCallbackData();                 // "menu:a"
    $c->client->answerCallbackQuery(callback_query_id: $c->update->getCallbackQueryId(), text: "You chose $data");
});
```

- `callback('exact', $h)` compares the whole string; it takes precedence over patterns.
- `callbackPattern('menu:*', $h)` uses `fnmatch()`; patterns are tried in registration order.
- Always answer with `answerCallbackQuery`, otherwise the client keeps showing the loading spinner.

## Admin-only commands

`ADMINS` in `.env` is a list of Telegram user IDs (numeric, comma-separated) considered bot administrators. `Bot::fromEnvFile()` exposes it as `$bot->admins` (`Bazzastyle\BazzaBot\Auth\AdminList`):

```
ADMINS=111111111,222222222
```

```php
$bot->router->command('ban', function (Context $context, string $args) use ($bot): void {
    if (!$bot->admins->isAdmin($context->update->getFromId())) {
        $context->client->sendMessage(chat_id: $context->update->getChatId(), text: 'Command reserved for administrators.');
        return;
    }
    // ...
});
```

`isAdmin()` also accepts `null` (update types without a `from`) and returns `false`. `AdminList` is independent of `Bot`: `new AdminList([111111111, 222222222])` or `AdminList::fromConfig($config)`.

> **Warning:** a PHP closure does **not** capture outer variables automatically. To use `$bot->admins` (or `$bot->database`) inside a handler you need an explicit `use ($bot)`. Alternatively use `$context->client` and `$context->logger`, always available on the `Context`.

## Middleware

A middleware implements `Bazzastyle\BazzaBot\Routing\MiddlewareInterface`. The pipeline is "onion-style": each middleware decides whether to call `$next($context)` (continue) or stop.

```php
use Bazzastyle\BazzaBot\Routing\{Context, MiddlewareInterface};

final class LoadUser implements MiddlewareInterface
{
    public function __construct(private readonly \Bazzastyle\BazzaBot\Database\Connection $db) {}

    public function process(Context $context, \Closure $next): void
    {
        $rows = $this->db->query('SELECT * FROM users WHERE telegram_id = :id', [['id', $context->update->getFromId(), 'int']]);
        $context->set('user', $rows[0] ?? null);   // pass data downstream

        $next($context);                           // continue; without this call the handler does not run
    }
}

$bot->router->middleware(new LoadUser($bot->database));
```

- `Context::set()/get()/has()` is the attribute bag used to pass data from middleware to handlers.
- `Context::stopPropagation()` halts the pipeline: no further middleware or handler will run.
- Middleware run in registration order.

## One file per update type

Commands and callbacks cover the most common cases, but a bot often needs to react to other types too (poll, `my_chat_member`, `chat_join_request`, `inline_query`…). `Router::onUpdateType()` registers a handler for a specific type (enum `Bazzastyle\BazzaBot\Update\UpdateType`):

```php
use Bazzastyle\BazzaBot\Update\UpdateType;

$bot->router->onUpdateType(UpdateType::Poll, function (Context $context): void {
    $poll = $context->update->raw->poll;   // no dedicated accessor: raw Telegram stdClass
    // ...
});
```

`onUpdateType()` keeps **only one** handler per type (the last one registered wins) and takes part in the "first match wins" rule. When several modules need to react to the same event (statistics, audit, moderation…) use `listen()`: all the listeners of the type run, in registration order, after the middleware and before routing, which still picks its single handler.

```php
$bot->router->listen(UpdateType::Message, fn (Context $c) => $stats->count($c->update));
$bot->router->listen(UpdateType::Message, fn (Context $c) => $audit->log($c->update));
$bot->router->command('start', $startHandler);   // runs anyway, after the two listeners
```

### Update types (`UpdateType`)

| Case | Value | Case | Value |
|---|---|---|---|
| `Message` | `message` | `CallbackQuery` | `callback_query` |
| `EditedMessage` | `edited_message` | `ShippingQuery` | `shipping_query` |
| `GuestMessage` | `guest_message` | `PreCheckoutQuery` | `pre_checkout_query` |
| `ChannelPost` | `channel_post` | `PurchasedPaidMedia` | `purchased_paid_media` |
| `EditedChannelPost` | `edited_channel_post` | `Poll` | `poll` |
| `BusinessConnection` | `business_connection` | `PollAnswer` | `poll_answer` |
| `BusinessMessage` | `business_message` | `MyChatMember` | `my_chat_member` |
| `EditedBusinessMessage` | `edited_business_message` | `ChatMember` | `chat_member` |
| `DeletedBusinessMessages` | `deleted_business_messages` | `ChatJoinRequest` | `chat_join_request` |
| `MessageReaction` | `message_reaction` | `ChatBoost` | `chat_boost` |
| `MessageReactionCount` | `message_reaction_count` | `RemovedChatBoost` | `removed_chat_boost` |
| `InlineQuery` | `inline_query` | `ManagedBot` | `managed_bot` |
| `WidgetQuery` | `widget_query` | `Subscription` | `subscription` |
| `SharedWidgetQuery` | `shared_widget_query` | `Unknown` | unrecognized type |
| `ChosenInlineResult` | `chosen_inline_result` | | |

`UpdateType::detect(\stdClass $update)` determines the type of a raw update; types the framework does not know yield `Unknown` instead of breaking.

### Example files in `examples/updates/`

| File | Update types |
|---|---|
| `message.php` | `message` (only if not a recognized command) and the `/start`, `/ping`, `/menu`, `/ban`, `/note` commands |
| `callback.php` | `callback_query` (only if no `callback()`/`callbackPattern()` matched) |
| `my_chat_member.php` | `my_chat_member` (the bot is added/removed/promoted) |
| `chat_member.php` | `chat_member` (another user joins/leaves/changes status) |
| `request.php` | `chat_join_request` |
| `boost.php` | `chat_boost`, `removed_chat_boost` |
| `poll.php` | `poll`, `poll_answer` |
| `inline.php` | `inline_query`, `chosen_inline_result` |
| `shipping.php` / `checkout.php` / `purchased.php` | `shipping_query` / `pre_checkout_query` / `purchased_paid_media` |
| `reaction.php` | `message_reaction`, `message_reaction_count` |
| `channel.php` | `channel_post`, `edited_channel_post` |
| `business.php` | `business_connection`, `business_message`, `edited_business_message`, `deleted_business_messages` |
| `widget.php` | `widget_query`, `shared_widget_query` |
| `managed_bot.php` | `managed_bot` |
| `subscription.php` | `subscription` |

> **Note:** `guest_message` has no dedicated file: it has the same shape as `message`, so `getText()`, `getChatId()`, `getCommand()`… work identically and commands already registered keep working. Reply with `answerGuestQuery()` instead of `sendMessage()`.

## The `Update` object

`Bazzastyle\BazzaBot\Update\Update` wraps Telegram's `stdClass` (available as `->raw`) with convenient accessors:

| Method | Returns |
|---|---|
| `getChatId()` | `int\|string\|null` — the update's chat |
| `getFromId()` / `getFromUsername()` | `?int` / `?string` — the sender |
| `getText()` | `?string` — text or caption |
| `getMessageId()` | `?int` |
| `getCallbackData()` / `getCallbackQueryId()` | `?string` |
| `getMessage()` | `?Message` — also the message a `callback_query` is attached to |
| `getFrom()` / `getChat()` | `?User` / `?Chat` (object types) |
| `isCommand()` / `getCommand()` / `getCommandArgs()` | Telegram's `/command` convention (`getCommandArgs()` is `null` when there are no arguments) |
| `isGroupChat()` | `bool` |
| `->updateId` | `int` — the `update_id` |
| `->type` | `UpdateType` |
| `->raw` | the original `\stdClass` |

`Update::fromJson()` and `Update::fromStdClass()` build one by hand (useful in tests).
