# bazzastyle/bazzabot

[![Tests](https://github.com/Bazzastyle/BazzaBot/actions/workflows/tests.yml/badge.svg?branch=master)](https://github.com/Bazzastyle/BazzaBot/actions/workflows/tests.yml)
[![Latest release](https://img.shields.io/packagist/v/bazzastyle/bazzabot)](https://packagist.org/packages/bazzastyle/bazzabot)
[![Downloads](https://img.shields.io/packagist/dt/bazzastyle/bazzabot)](https://packagist.org/packages/bazzastyle/bazzabot/stats)
[![PHP](https://img.shields.io/packagist/dependency-v/bazzastyle/bazzabot/php)](composer.json)
[![Coverage](https://codecov.io/gh/Bazzastyle/BazzaBot/graph/badge.svg)](https://codecov.io/gh/Bazzastyle/BazzaBot)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%208-brightgreen)](phpstan.neon)
[![License](https://img.shields.io/github/license/Bazzastyle/BazzaBot)](LICENSE)
[![API regeneration](https://github.com/Bazzastyle/BazzaBot/actions/workflows/regenerate-api.yml/badge.svg)](https://github.com/Bazzastyle/BazzaBot/actions/workflows/regenerate-api.yml)
[![Last commit](https://img.shields.io/github/last-commit/Bazzastyle/BazzaBot)](https://github.com/Bazzastyle/BazzaBot/commits/master)
[![Open issues](https://img.shields.io/github/issues/Bazzastyle/BazzaBot)](https://github.com/Bazzastyle/BazzaBot/issues)
[![Stars](https://img.shields.io/github/stars/Bazzastyle/BazzaBot?style=flat)](https://github.com/Bazzastyle/BazzaBot/stargazers)

[🇮🇹 Italiano](README.md) · 🇬🇧 English

Pure OOP PHP framework for building Telegram bots with the [Bot API](https://core.telegram.org/bots/api).
No runtime dependencies other than the native PHP extensions (`curl`, `json`, `mbstring`, `PDO`) and
`psr/log` (interfaces only). Concurrency through native `curl_multi`, no external event loop.

## Features

- **Full Telegram API coverage**: all 194 Bot API methods (v10.5.0) generated as typed PHP
  methods (required/optional parameters faithful to the official spec), regenerable
  with a single command whenever Telegram releases a new version (see `tools/generate-api.php`).
  `call(string $method, array $params)` remains available for methods added by Telegram before the
  last regeneration.
- **Telegram Types as PHP objects**: all Bot API objects (`InlineKeyboardMarkup`,
  `ReplyParameters`, `ChatPermissions`, ...) are classes generated in `src/Types/`, usable
  directly as arguments of the typed methods in place of raw associative arrays (see
  `tools/generate-types.php`).
- **Database**: PDO wrapper for mysql/pgsql/sqlite with runtime driver detection
  (fails with a clear error if the extension is not installed, instead of a cryptic PDO error).
- **Rate limiting**: token bucket compliant with the [Telegram limits](https://core.telegram.org/bots/faq#my-bot-is-hitting-limits-how-do-i-avoid-this)
  (30 msg/sec global, 1 msg/sec per chat, 20 msg/min per group), with automatic handling of 429s.
  In memory for polling, or file-based with a lock **shared across all processes** for webhook + PHP-FPM
  (see "Rate limit shared across processes").
- **Typed responses**: `->value()` on every generated method (`sendMessage()` gives a `Message`, `getChatAdministrators()` a list of `ChatMemberOwner`/`ChatMemberAdministrator`/...), `resultAs()` and the `Update::getMessage()`,
  `getFrom()`, `getChat()` accessors return `Types\*` objects instead of `stdClass` (see "Typed responses").
- **Failed updates in the webhook**: Telegram redelivers an update that responds with an error; the number of
  redeliveries is limited (see "Updates that fail in the webhook").
- **Compatibility guaranteed by tests**: a snapshot of the generated method signatures flags every change that
  would break callers, on every regeneration and in CI (see "Updating methods and types when a new Bot API version is released").
- **Concurrency**: `CurlMultiPool` for bulk operations (broadcast to many chats) without external dependencies.
- **Routing**: commands (with configurable prefix: `/`, `.`, `#`, ...), callback_data (exact or
  pattern), one handler per update type (poll, my_chat_member, inline_query, ...), text
  fallback, middleware pipeline.
- **Webhook and long polling**: same Router/application handlers, only the entrypoint changes.
- **Security**: `hash_equals()` for the webhook secret token, optional IP allowlist, prepared
  statements everywhere, secrets only from `.env`.
- **Logging**: PSR-3 compatible, file and Telegram chat handlers (for critical errors).

## Versions

Semantic Versioning, with a specific rule for the generated methods (**always use named arguments**): see
[VERSIONING.md](VERSIONING.md) (in Italian). The changes in each version are in [CHANGELOG.md](CHANGELOG.md) (in Italian).

## Installation

```bash
composer require bazzastyle/bazzabot
```

Or, to develop/extend it locally, as a path repository (as already done for the
other `bazzastyle/*` packages in this project):

```json
{
    "repositories": [
        {"type": "path", "url": "../bazzabot"}
    ],
    "require": {
        "bazzastyle/bazzabot": "*"
    }
}
```

## Quick start

```php
<?php
require __DIR__ . '/vendor/autoload.php';

use Bazzastyle\BazzaBot\Bot;
use Bazzastyle\BazzaBot\Routing\Context;

$bot = Bot::fromEnvFile(__DIR__ . '/.env');

$bot->router->command('start', function (Context $context): void {
    $context->client->sendMessage(chat_id: $context->update->getChatId(), text: 'Hi! I am alive.');
});

// Webhook: $bot->handleWebhook(secretHeader: ..., sourceIp: ...);
// Long polling: $bot->runPolling();
```

See `examples/` for a complete bot (bootstrap, webhook and polling entrypoints) and `.env.example`
for all the supported configuration variables.

### Commands and custom prefixes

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

### Admin-only commands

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

#### The command as seen by middleware and handlers

`Update::getCommand()` only knows the Telegram convention (`/command`). What the `Router` actually routes, with the
prefixes from `COMMAND_PREFIXES`, is provided by the `Context`, already available to middleware (it is computed before the pipeline):

```php
$context->command();           // "ban"   for "/ban x", ".ban x" and "#BAN x" (lowercase, without prefix and without @bot)
$context->commandArguments();  // "x"     ("" if there are no arguments, null if it is not a command)
$context->commandPrefix();     // "/", "." or "#": which prefix introduced it
```

A text that is not a command for the `Router` (for example `/start` when the prefixes are only `.`) gives `null`. A
`Context` that did not go through a `Router` falls back to `Update::getCommand()`.

### One file per update type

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

### Webhook setup web page

`examples/setup.php` is a web page (Bootstrap + select2, no extra server-side
dependencies) to set/remove the webhook of the bot configured in `examples/.env` (the same file
used by `bootstrap.php`) — **one bot at a time**, it is not meant to manage multiple tokens from the
same source code:

1. Copy `examples/.env.example` to `examples/.env` (if you have not already done so for `bootstrap.php`).
2. Open `setup.php` in the browser: it pre-fills token/URL/secret from `examples/.env` and shows the current
   webhook status (registered URL, pending updates, last error). The token
   can still be overwritten by hand in the form (e.g. for a quick test).
3. Set the URL, certificate (optional, for self-signed), IP, max connections, the update types
   to receive and a secret token, then press "Set" (or "Remove" to delete the webhook).

The page uses `TelegramClient::setWebhook()`/`deleteWebhook()`/`getWebhookInfo()` (the same
classes as the framework, not a separate HTTP client).

To configure **multiple bots** sharing the same `webhook.php` (see the next section
"Multiple bots, same code"), use this page once for each token, setting as URL
`.../webhook.php?api=<bot token>` — the page itself remains single-bot, only the URL
you type in the "URL" field changes.

> Security: anyone who can access this page can change the webhook of the bot configured in
> `examples/.env`. Do not expose it publicly without protection — set the environment variable
> `SETUP_ACCESS_TOKEN` to require `?access_token=...` on every request, or restrict
> access via webserver/IP, or delete the file after use.

### Multiple bots, same code (a single shared webhook.php)

The framework supports the case of **a single `webhook.php` deployed only once**, serving N
distinct bots, telling them apart by the token passed in the webhook URL — the same approach
already used in this project by other bots (e.g. `ProjectOneXBot/index.php`, which reads `$_GET['api']`).

How it works:

1. A single shared `.env` contains the configuration common to all bots (secret token,
   database, rate limit, command prefixes, ...) and **leaves `TELEGRAM_BOT_TOKEN` empty**.
2. For each bot, you set the webhook on Telegram pointing to the same file, with that
   bot's token in the query string: `https://yourhost/webhook.php?api=<bot-token>` (you can do it with
   `examples/setup.php`: type this URL in the "URL" field).
3. `Bot::fromEnvFile()` accepts an optional second parameter, the token to use instead of
   the one in `.env`; `examples/bootstrap.php` already passes it automatically from `$_GET['api']`:

```php
// examples/bootstrap.php
$bot = Bot::fromEnvFile(__DIR__ . '/.env', $_GET['api'] ?? null);
```

When Telegram calls `webhook.php?api=<bot-token>`, that token is used to build
the `TelegramClient` of that single request (so the bot's replies come from the
right bot), while secret token, database, rate limit and logging remain those of the shared
`.env`. In polling mode (`poll.php`, CLI) `$_GET` is always empty: the token goes back to being
the one from `.env`, with no changes needed.

> Security: the webhook secret token (`TELEGRAM_WEBHOOK_SECRET`, verified with
> `hash_equals()` independently of `?api=`) remains the only real access barrier — it must
> be the same for all bots sharing the `.env`, set the same way when you
> configure each webhook. The value of `?api=` is not validated against anything: it only serves to
> choose which token to use for replying, not to authorize the request.

### Covering the entire Telegram API

Every Bot API method is available as a typed PHP method, with required parameters
as positional arguments and optional ones as named arguments:

```php
$bot->client->sendMessage(chat_id: $chatId, text: 'Hello', parse_mode: 'HTML');

$bot->client->promoteChatMember(
    chat_id: $chatId,
    user_id: $userId,
    can_delete_messages: true,
);
```

For a method added by Telegram after the last regeneration (so not yet present in
`src/Http/GeneratedMethods.php`), use `call()` with an explicit array:

```php
$bot->client->call('someBrandNewMethod', ['chat_id' => $chatId]);
```

The magic `__call()` also works, with named arguments as on the generated methods (or with a single array):

```php
$bot->client->someBrandNewMethod(chat_id: $chatId, flag: true);
$bot->client->someBrandNewMethod(['chat_id' => $chatId]);
```

Positional arguments (or ones mixed with named ones) are rejected with `BadMethodCallException`: without a generated
signature there is no name to give the parameter.

### Using Types as objects instead of arrays

Every Bot API object (`InlineKeyboardMarkup`, `InlineKeyboardButton`, `ReplyParameters`,
`ChatPermissions`, `InputMediaPhoto`, ...) is a class in `Bazzastyle\BazzaBot\Types\`: readonly,
with required fields as positional parameters and optional ones as named arguments,
and it implements `\JsonSerializable`. The generated typed methods accept them directly in place
of the raw array:

```php
use Bazzastyle\BazzaBot\Types\InlineKeyboardButton;
use Bazzastyle\BazzaBot\Types\InlineKeyboardMarkup;

$markup = new InlineKeyboardMarkup(inline_keyboard: [
    [
        new InlineKeyboardButton(text: 'Menu', callback_data: 'menu:main'),
        new InlineKeyboardButton(text: 'Website', url: 'https://example.com'),
    ],
]);

$bot->client->sendMessage(chat_id: $chatId, text: 'Choose:', reply_markup: $markup);
```

A raw associative array is still always accepted as an alternative (useful for fields
not yet modeled or for those who prefer to build it by hand): every parameter typed against a
Type also accepts `array`. Nested objects (e.g. the buttons inside the keyboard) are
serialized recursively and automatically by `json_encode()`.

The "abstract" types of the Telegram spec (e.g. `InputMedia`, `ChatMember`, `BotCommandScope`, which
in the official documentation are "must be one of...") become PHP marker interfaces
(`interface InputMedia extends \JsonSerializable {}`), implemented by the respective concrete
classes (`InputMediaPhoto`, `InputMediaVideo`, ...), so a parameter typed `InputMedia|array`
accepts any concrete variant.

`Bazzastyle\BazzaBot\Http\InputFile` (upload of local files) remains a separate, non-generated
class: it represents a different concept (a file on the local filesystem), not a Bot API
data object.

#### Updating methods and types when a new Bot API version is released

`src/Http/GeneratedMethods.php` and every class/interface in `src/Types/` are generated
automatically by `tools/generate-methods.php` and `tools/generate-types.php` from the
machine-readable spec maintained by the community at
[davtur19/TuriBotGen](https://github.com/davtur19/TuriBotGen) (the same source used by
`bazzastyle/bazzabot`), kept aligned with every official Bot API release. To regenerate
everything after a Telegram update:

```bash
php tools/generate-api.php   # equivale a: generate-types.php + generate-methods.php + generate-registry.php
composer dump-autoload       # only if new Types (new classes) were added
composer test
```

After regeneration `generate-api.php` runs `tools/check-signatures.php` by itself (see below) and exits with
exit code 1 if it finds changes that would break callers. `composer regenerate` does everything in sequence:
regenerates, checks the signatures and runs the tests.

The commands completely rewrite the generated files (in `src/Types/` only the files
that have the "AUTO-GENERATED" header are deleted, so as not to touch any files added by hand by mistake):
review the diff (`git diff` if the package is versioned) before committing. Never edit
the generated files by hand — the changes would be lost on the next regeneration.

### Typed responses

Types describe what you send, but also what you receive. Every generated method knows what Telegram returns, and
`value()` gives it to you already typed:

```php
$message = $bot->client->sendMessage(chat_id: $chatId, text: 'Ciao')->value();   // Message
$message->message_id;                    // int
$message->chat->type;                    // Chat, not stdClass
$message->entities;                      // list<MessageEntity>

$admins = $bot->client->getChatAdministrators(chat_id: $groupId)->value();       // list<ChatMember>
foreach ($admins as $admin) {
    if ($admin instanceof ChatMemberOwner) { /* ... */ }                          // creator
    if ($admin instanceof ChatMemberAdministrator) { $admin->can_delete_messages; }
}

$bot->client->deleteMessage(chat_id: $chatId, message_id: 5)->value();           // bool
$bot->client->getChatMemberCount(chat_id: $groupId)->value();                    // int

// Inside a handler:
$context->update->getMessage(); // ?Message (also the message a callback_query is attached to)
$context->update->getFrom();    // ?User
$context->update->getChat();    // ?Chat
```

- The type is also in the docblock (`@return TelegramResponse<Message>`, `TelegramResponse<list<ChatMember>>`), so
  PHPStan and the IDE know it; the native signature remains `TelegramResponse`, which is why nothing changes for existing
  code. A method that can respond in two ways (`editMessageText`: `Message` or `true`) gives whichever arrived.
- `value()` throws `TelegramApiException` if the response is not `ok` (like `throwIfError()`) and `HydrationException` if the
  result does not have the documented shape. The raw result remains in `$response->result`. For a method the
  framework does not know (a `call()` for a newer Bot API method) `value()` returns the decoded result.
- `resultAs($class)` and `resultListAs($class)` remain for those who want to choose the class.
- Hydration is recursive: nested objects (`$message->chat`), **lists** including lists of lists (`$message->entities`,
  `$markup->inline_keyboard[0][0]`) and **abstract types** (`MessageOrigin`, `ChatMember`, `ReactionType`,
  `TransactionPartner`, ...), whose concrete class is chosen from the discriminating field (`type`, `status` or `source`).
  Serializing the result with `json_encode()` gives back the same payload.
- These remain associative arrays: an abstract value with a missing or **unknown** discriminator (a variant added by
  a newer Bot API: your code does not break), and the three abstract types without a discriminator (`MaybeInaccessibleMessage`,
  `InlineQueryResult`, `InputMessageContent`). Fields that your version of the Types does not know are ignored.
- The tables used (what each method returns, which fields are lists, which discriminator) are in
  `src/Http/TypeRegistry.php`, generated by `tools/generate-registry.php`; a test checks that it is consistent with
  Types and methods, so a partial regeneration does not go unnoticed.

### Updates that fail in the webhook

If a handler throws an exception, `handleWebhook()` responds 500 and Telegram **redelivers the same update**: useful for
a momentary failure (database down for a second), but an update that always makes the code fail would repeat
forever. `WEBHOOK_MAX_RETRIES` (default `3`) limits redeliveries: until the budget is exhausted it responds 500,
then the update is written to the log as discarded (level `critical`) and acknowledged with 200.

| `WEBHOOK_MAX_RETRIES` | Behavior |
|---|---|
| `3` (default) | up to 3 redeliveries, then discard |
| `0` | no redelivery: discard on the first error |
| `-1` | unlimited (previous behavior) |

The counters are small files in `<APP_LOG_PATH folder>/webhook_failures_<bot-id>/`, shared across processes and
cleaned up after 24 hours; they reset as soon as the update succeeds. If the folder is not writable the limit is disabled
with a warning in the log instead of stopping the webhook. `handleWebhook()` returns the HTTP status sent. Outside
`Bot` it is used by passing a `Webhook\FailureTracker` to the `WebhookHandler` constructor.

In polling, an update whose handler fails is written to the log (with its `update_id`) and skipped.

### Rate limit shared across processes

With webhook + PHP-FPM every request is a new process: in-memory buckets would always restart full and the limits
would not hold across concurrent requests. With `RATE_LIMIT_STORAGE=file` the state (global bucket, per-chat, per-group and
the 429 penalties) lives in a JSON file protected by `flock`, common to all processes:

```
RATE_LIMIT_STORAGE=file
# optional; default: <folder of APP_LOG_PATH>/rate_limit_<bot-id>.json
RATE_LIMIT_STORAGE_PATH=/var/www/bots/MioBot/var/rate_limit.json
```

The file is per bot (the limits are per token): different bots sharing the same `.env` use different files, named
with a hash of the token (never the token). It contains only recently active chats. If the file cannot be read or locked at
runtime the request goes through without waiting: the safety net remains the handling of 429s in `TelegramClient`. The default
remains `memory` (correct for polling, no behavior change for those who set nothing).

### Concurrent broadcast

```php
foreach ($bot->client->broadcast('sendMessage', $chatIds, ['text' => 'News!']) as $chatId => $response) {
    if (!$response->ok) {
        $bot->logger->warning('Send failed', ['chat_id' => $chatId, 'description' => $response->description]);
    }
}
```

The rate limiter is applied automatically to both single and concurrent calls.

### Database

```php
if ($bot->database !== null) {
    $bot->database->execute(
        'INSERT INTO users (telegram_id, name) VALUES (:id, :name)',
        [['id', $context->update->getFromId(), 'int'], ['name', 'Mario', 'str']],
    );
}
```

If `DB_DRIVER` requires a PDO extension that is not installed, a `ConfigException` is thrown
with the exact name of the extension to enable (e.g. `ext-pdo_sqlite`), instead of a cryptic
PDO error.

Complete example — table creation if it does not exist, insert and select — in the `/note` command of
`examples/updates/message.php`: it uses `$db->pdo()->getAttribute(PDO::ATTR_DRIVER_NAME)` to
choose at runtime the correct auto-increment key syntax (sqlite/pgsql/mysql
differ), then `execute()` for `CREATE TABLE IF NOT EXISTS`/`INSERT` and `query()` for the
`SELECT`, always with parameters bound as `[name, value, type]` tuples (never string
concatenation in the SQL).

### Signature compatibility

The Telegram spec can change between versions the order of the fields or which ones are required (Bot API 10.5.0
made `chat_id` optional: a positional `sendMessage($chatId, 'text')` would have passed `$chatId` as the text).
`tests/Fixtures/method-signatures.json` records the signature of all the generated methods, and
`tools/check-signatures.php` (and `SignatureCompatibilityTest`, in CI) compare them with the current one. They flag as
**breaking**: removed method, removed or moved parameter, parameter that becomes required or that accepts fewer types,
new required parameter, changed return type. Compatible instead are: new methods, new optional parameters
**at the end**, a parameter that goes from required to optional, a type that widens.

For parameters it is still best to always use named arguments (`chat_id: $id`), which do not depend on order.

If a break is intended, it must be released as a major version; after reviewing it, record the new baseline with
`php tools/snapshot-signatures.php` (or `composer snapshot-signatures`) and commit it together with the regeneration.

### Continuous integration

- `.github/workflows/tests.yml`: on every push and pull request it runs the signature check and tests on PHP 8.2–8.5, with
  `pdo_sqlite` enabled (database tests are not skipped) and failing on deprecations and warnings.
- `.github/workflows/regenerate-api.yml`: every Monday (and on demand) it regenerates methods and Types from the spec, checks the
  signatures, runs the tests and opens a pull request. If there are breaks or failed tests the PR is a **draft** with the problem
  written in the description, so it is not merged by distraction. PRs opened with `GITHUB_TOKEN` do not trigger the other
  workflows: set the `REGEN_TOKEN` secret (a personal access token) to have `Tests` run on the PR as well.

## Log rotation

Logs no longer end up in a single growing file: with `LOG_RETENTION_DAYS` (default **7**) each day has its own file,
`var/bot-2026-12-29.log` for `APP_LOG_PATH=var/bot.log`, and files older than that many days (today included) are deleted.

```dotenv
APP_LOG_PATH=var/bot.log
LOG_RETENTION_DAYS=7   # 0 = no rotation: a single var/bot.log file, as before
```

- There is no `rename`: each process (PHP-FPM or CLI) computes today's file name and writes it with `flock`, so
  several processes together do not step on each other's toes. Cleanup happens when a process creates the file of a new day.
- Only files named exactly `name-YYYY-MM-DD.extension` are deleted, dated from the name and not from the modification
  date. The old `var/bot.log` (and any other file) is never touched: after the update it stays there, and
  you can delete it by hand.
- The day changes according to the PHP timezone, the same one that appears in the log lines.
- If the CLI runs as a different user from PHP-FPM, whoever writes first on a given day creates the file with their own
  permissions: keep the logs folder writable by both (same user, or a common group with `chmod g+ws`), otherwise
  the other cannot write and the lines are silently lost.
- Using `FileLogger` directly: `new FileLogger($path, 'bot', 'info', retentionDays: 7)`; the default is 0 (no rotation).

## Webhook idempotency

Telegram can deliver the same `update_id` twice (a retry after a slow response, two deliveries in parallel).
With `WEBHOOK_DEDUP_TTL` (default 21600 seconds, `0` disables) an update already handled, or being handled in another
process, is acknowledged with 200 **without running any handler**. The state is in small files with `flock`
(`webhook_updates_<bot>/`), shared across PHP-FPM processes.

- An update whose handler throws an exception is **not** marked as handled: the redelivery that Telegram requests (500) is
  executed. It becomes so when it succeeds, or when it exhausts the `WEBHOOK_MAX_RETRIES` budget and is discarded.
- If the process dies midway (fatal error, timeout) the claim is released by the shutdown function; if it dies
  without being able to do so (`kill -9`, out of memory) the claim expires after 60 seconds.
- If the state cannot be read or written the update goes through anyway: better to handle it twice than to lose it.
- Polling does not need it: the `getUpdates` offset already avoids repetitions.

## Testing your handlers without a network

`Bazzastyle\BazzaBot\Testing\FakeTelegram` is a real `TelegramClient` connected to a fake transport: the handlers run
unchanged, but nothing leaves the process. PHPUnit is needed only if you use it in your tests (the assertions are PHPUnit's;
without PHPUnit they throw `AssertionError`).

```php
use Bazzastyle\BazzaBot\Testing\FakeTelegram;

$telegram = FakeTelegram::create();
$telegram->reply('sendMessage', ['message_id' => 5, 'date' => 1, 'chat' => ['id' => 7, 'type' => 'private']]);

$router = (new Router())->command('start', function (Context $c): void {
    $c->client->sendMessage(chat_id: $c->update->getChatId(), text: 'Welcome');
});

$telegram->dispatch($router, [
    'update_id' => 1,
    'message' => ['message_id' => 1, 'date' => 1, 'chat' => ['id' => 7, 'type' => 'private'], 'text' => '/start'],
]);

$telegram->assertSent('sendMessage', ['chat_id' => 7, 'text' => 'Welcome'], times: 1);
```

- `reply($method, $result)` and `fail($method, $code, $description, $parameters)` queue responses (user who
  blocked the bot, 429, `migrate_to_chat_id`...); `failNetwork($method)` simulates a network error. With no responses queued
  every call succeeds with `true`.
- `assertSent()` compares only the listed parameters, after a JSON round trip: a `Types\*` object and its equivalent
  array are the same thing. `requests()` returns all the recorded calls.
- Retries are disabled by default (`create(maxRetries: 1)` to try them), so the tests do not sleep.
- To build a client with your own settings, pass a `Testing\FakeTransport` (implements `HttpTransport`) as the
  last parameter of `TelegramClient`.

## Telegram errors: 5xx, migrated groups, users who block the bot

- **5xx**: `TelegramClient::call()` also retries (same `maxRetries` budget as network errors, wait 0.5 s × attempt)
  5xx responses, including those from a proxy with an HTML body. Once the budget is exhausted it returns the failed response.
  Can be disabled with `TELEGRAM_RETRY_SERVER_ERRORS=false`. Careful: a 502/504 can hide a message already
  delivered, which in that case is sent twice.
  The same applies to `callMany()` and `broadcast()`: on each round **only** the requests that got a
  5xx are resent (never those that succeeded or failed with a 4xx), with the same budget and the same wait. Network errors and 429s in bulk
  are not resent: the failed response is returned for that request.
- **Group turned into a supergroup**: Telegram responds 400 with `parameters.migrate_to_chat_id`. Register a listener and
  `call()` repeats the request (once) on the new id:

```php
$bot->client->onChatMigrated(function (int|string $old, int $new): void {
    // update the database: the old id is no longer valid
});
```

  Without a listener the failed response is returned unchanged (`$response->getMigrateToChatId()`). `callMany()` and
  `broadcast()` notify the listener but do not resend the message.
- **Unreachable recipient** (user who blocked the bot, deactivated user, bot removed from the group, nonexistent
  chat): `onRecipientUnreachable()` is called by `call()`, `callMany()` and `broadcast()`, and on the response
  there are `isBotBlocked()`, `isChatUnavailable()` and `isRecipientUnreachable()`. A listener that throws
  an exception is logged and ignored.

```php
$bot->client->onRecipientUnreachable(function (int|string $chatId, TelegramResponse $r): void {
    // segna la chat come inattiva ed escludila dai prossimi invii
});
```

## Tests

```bash
composer install
composer test
```

Tests that require an unavailable PDO driver are skipped automatically
(`markTestSkipped`); the "driver not available" test is instead skipped when the driver is
present (it verifies the opposite path).

### Quality: static analysis and coverage

```bash
composer analyse          # PHPStan livello 8 su src/ (esclusi i file generati)
composer test:coverage    # phpunit + build/clover.xml (needs xdebug in coverage mode or pcov)
composer check-coverage   # fails if line coverage is below the threshold
```

- With xdebug: `XDEBUG_MODE=coverage composer test:coverage`. phpdbg is **no longer** supported by PHPUnit.
- Current coverage ≈ 95% of the lines of `src/` (excluding `src/Types` and `GeneratedMethods.php`); the CI threshold
  (`COVERAGE_MIN` in `.github/workflows/tests.yml`) is 90 and should be raised over time.
- `TelegramClient`, `CurlMultiPool` and `PollingRunner` are tested against a **fake Telegram server**
  (`tests/Support/FakeTelegramServer.php`, a local event-driven PHP process): no test touches the real network.
  It simulates API errors, 429s with `retry_after`, malformed responses, timeouts and delays, and makes it possible to measure the
  concurrency of `callMany()`/`broadcast()`.
- `NamedArgumentsHygieneTest` fails if a positional call to a generated method appears in `src/`, `examples/`, `tools/` or in the README examples
  (the signature follows the Telegram schema and its order can change).

## Design notes

- No `exit()`/network calls inside the database layer: errors always bubble up as
  `DatabaseException`.
- The default rate limiter (`RATE_LIMIT_STORAGE=memory`) keeps the buckets in process memory: it is correct for
  polling but not for webhook + PHP-FPM, where `RATE_LIMIT_STORAGE=file` is needed (see "Rate limit shared across processes").
- The webhook IP allowlist is optional and disabled by default: the source IP must be passed
  explicitly by whoever integrates the framework, never read automatically from spoofable headers.
- The Telegram logger (`TelegramLogHandler`) uses a dedicated client connected only to the file
  logger, to prevent a prolonged Telegram outage from triggering a loop of failed notifications
  that log each other.
