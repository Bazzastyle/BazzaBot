[← README](../../README.en.md) · [🇮🇹 Italiano](../routing.md) · 🇬🇧 English

# Routing and handlers

## Commands and custom prefixes

By default the `Router` recognizes commands with `/` (the standard Telegram convention), but the
prefix is configurable through `COMMAND_PREFIXES` in `.env` (comma-separated list: e.g.
`COMMAND_PREFIXES=/,.,#`). With multiple prefixes configured, `/ban`, `.ban` and `#ban` all trigger
the same handler — register it only once, without the symbol:

```php
$bot->router->command('ban', function (Context $context, string $args): void {
    // $args is the raw text after the command name, in full:
    //   "/ban @mario spam in the group"  -> $args = "@mario spam in the group"
    //   ".ban @mario"                    -> $args = "@mario"
    //   "#ban free text"                 -> $args = "free text"
    //   "/ban" (no arguments)            -> $args = ""
    // Splitting a username from a reason (or any other token) is up to the handler:
    [$target, $reason] = array_pad(explode(' ', $args, 2), 2, null);
});
```

If you assemble the `Router` by hand instead of using `Bot::fromEnvFile()`, pass the prefixes to the
constructor: `new Router(['/', '.', '#'])` (default `['/']` if omitted).

> Note on the `.env` file: if a prefix is `#` and there are spaces before it in the value (e.g.
> `COMMAND_PREFIXES=/, ., #`), the parser interprets it as the start of a comment and truncates the
> value. Write the value without spaces (`COMMAND_PREFIXES=/,.,#`) or enclose it in double
> quotes (`COMMAND_PREFIXES="/, ., #"`).

## Admin-only commands

`ADMINS` in `.env` is a list of Telegram user IDs (numeric, comma-separated) considered
bot administrators: `Bot::fromEnvFile()` exposes it as `$bot->admins`
(`Bazzastyle\BazzaBot\Auth\AdminList`), ready for a check in any handler:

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

`isAdmin()` also accepts `null` (e.g. for update types without a `from`, where
`getFromId()` returns `null`) and simply returns `false`, with no need for a
separate check. `AdminList` is independent of `Bot`: you can build it by hand
(`new AdminList([111111111, 222222222])`) or from any `Config`
(`AdminList::fromConfig($config)`), even outside `Bot::fromEnvFile()`.

> `$bot` is not captured automatically in a closure (see the gotcha described further below):
> an explicit `use ($bot)` is needed to use `$bot->admins` inside a handler, as in the example above
> and in `examples/updates/message.php` (the `/ban` command).

### The command as seen by middleware and handlers

`Update::getCommand()` only knows the Telegram convention (`/command`). What the `Router` actually routes, with the
prefixes from `COMMAND_PREFIXES`, is provided by the `Context`, already available to middleware (it is computed before the pipeline):

```php
$context->command();           // "ban"   for "/ban x", ".ban x" and "#BAN x" (lowercase, without prefix and without @bot)
$context->commandArguments();  // "x"     ("" if there are no arguments, null if it is not a command)
$context->commandPrefix();     // "/", "." or "#": which prefix introduced it
```

A text that is not a command for the `Router` (for example `/start` when the prefixes are only `.`) gives `null`. A
`Context` that did not go through a `Router` falls back to `Update::getCommand()`.

## One file per update type

Commands and callback_data cover the most common cases, but a bot often also needs to react to other
update types (poll, my_chat_member, chat_join_request, inline_query, ...). `Router::onUpdateType()`
registers a handler for a specific type (enum `Bazzastyle\BazzaBot\Update\UpdateType`):

```php
use Bazzastyle\BazzaBot\Update\UpdateType;

$bot->router->onUpdateType(UpdateType::Poll, function (Context $context): void {
    $poll = $context->update->raw->poll; // no dedicated accessors: raw Telegram stdClass
    // ...
});
```

`onUpdateType()` keeps **only one** handler per type (the last one registered wins) and takes part in the "first match
wins" rule. When several modules need to react to the same event (statistics, audit, moderation...) use `listen()`:
all the listeners of the type run, in registration order, after the middleware and before routing, which then
still picks its single handler.

```php
$bot->router->listen(UpdateType::Message, fn (Context $c) => $stats->count($c->update));
$bot->router->listen(UpdateType::Message, fn (Context $c) => $audit->log($c->update));
$bot->router->command('start', $startHandler);   // runs anyway, after the two listeners
```

A listener that calls `$context->stopPropagation()` stops the subsequent listeners and the routing.

`examples/updates/` contains one file for each type not handled by command/callback (one per
file as in `vendor/bazzastyle/bazzabot/example/update/`, but here each file registers itself
on `$bot->router` instead of being conditionally included by a central dispatcher):

| File | Update types |
|---|---|
| `message.php` | `message` (only if it is not a recognized command — see note below) |
| `callback.php` | `callback_query` (only if `callback_data` did not find a registered `callback()`/`callbackPattern()` — see note below) |
| `my_chat_member.php` | `my_chat_member` (the bot is added/removed/promoted) |
| `chat_member.php` | `chat_member` (another user joins/leaves/changes status) |
| `request.php` | `chat_join_request` |
| `boost.php` | `chat_boost`, `removed_chat_boost` |
| `poll.php` | `poll`, `poll_answer` |
| `inline.php` | `inline_query`, `chosen_inline_result` |
| `shipping.php` | `shipping_query` |
| `checkout.php` | `pre_checkout_query` |
| `purchased.php` | `purchased_paid_media` |
| `reaction.php` | `message_reaction`, `message_reaction_count` |
| `channel.php` | `channel_post`, `edited_channel_post` |
| `business.php` | `business_connection`, `business_message`, `edited_business_message`, `deleted_business_messages` |
| `widget.php` | `widget_query`, `shared_widget_query` |
| `managed_bot.php` | `managed_bot` |
| `subscription.php` | `subscription` |

`examples/bootstrap.php` loads them all automatically (`glob(__DIR__ . '/updates/*.php')`):
to handle a new type just add a file there, without touching `bootstrap.php`.

`message.php` and `callback.php` are the only two that sit alongside a more
specific mechanism that already exists, instead of being the sole handler of the type, and they are also the place where
the registrations themselves live:

- **`examples/updates/message.php`**: here are both the commands (`/start`, `/ping`, `/menu`,
  `/ban`, registered with `command()`) and the fallback for messages that are not a recognized
  command (`onUpdateType(UpdateType::Message, ...)`).
- **`examples/updates/callback.php`**: here are both the menu-specific callback
  (`callbackPattern('menu:*', ...)`) and the fallback for unrecognized `callback_data`
  (`onUpdateType(UpdateType::CallbackQuery, ...)`).

The `Router` always tries `command()` first (for messages) and `callback()`/`callbackPattern()`
(for callback_query), and only if **none** of these matches does it reach the respective
`onUpdateType()` in the same file — exactly as in the reference `isset()`-based dispatcher,
where `update/callback.php` is included only when the update is a `callback_query` (here, in
addition, only if it was not already handled by a more specific `callback()`/`callbackPattern()` registered
earlier in the same file). To add a new command or a new callback, edit
`message.php`/`callback.php` directly (or add another `command()`/`callbackPattern()`
in a separate file: they are all loaded by `bootstrap.php` anyway). Full order of
attempts: commands → exact callbacks/patterns → `onUpdateType()` (any type, including
`message`/`callback_query`) → `onText()` → `fallback()`.

> Careful if you write closures that use `$bot` (e.g. `$bot->logger`) inside a file loaded by
> `bootstrap.php`: PHP does not automatically capture outer variables in a closure. Use
> `$context->logger`/`$context->client` (always available on the `Context` object passed as a
> parameter) instead of `$bot->...`, or explicitly declare `use ($bot)`.

> `guest_message` (type `UpdateType::GuestMessage`) has no dedicated file: it has the same shape
> as `message` (same `Message` object), so `Update` treats it the same way —
> `getText()`/`getChatId()`/`getCommand()`/etc. work identically, and the commands already registered
> with `command()` keep working. Reply with `answerGuestQuery()` instead of
> `sendMessage()` (see the [official documentation](https://core.telegram.org/bots/api#update)).
