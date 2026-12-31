[← README](../../README.en.md) · [🇮🇹 Italiano](../installation.md) · 🇬🇧 English

# Installation and quick start

## Requirements

| Requirement | Notes |
|---|---|
| PHP ^8.2 | tested on 8.2, 8.3, 8.4 and 8.5 |
| `ext-curl`, `ext-json`, `ext-mbstring`, `ext-pdo` | required |
| `ext-pdo_sqlite` / `ext-pdo_mysql` / `ext-pdo_pgsql` | only for the database driver you use |
| `ext-pcntl` | recommended: clean shutdown of polling (SIGINT/SIGTERM) |
| `psr/log` ^3.0 | installed by Composer |

## Installing with Composer

```bash
composer require bazzastyle/bazzabot
```

To develop or extend the framework locally, use a `path` repository (the framework folder next to your project):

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

> **Note:** pin the major series, for example `"bazzastyle/bazzabot": "^4.0"` (accepts 4.x, never 5). To stay on series 3 use `^3.8`. The 2.x series is a different framework (namespace `BazzaBot`). See [Versions and security](../../VERSIONING.en.md).

## First bot

1. Create the bot with [@BotFather](https://t.me/BotFather) and copy the token.
2. Create the project folder and copy `examples/.env.example` to `.env`, setting at least `TELEGRAM_BOT_TOKEN`.
3. Write a PHP file:

```php
<?php
require __DIR__ . '/vendor/autoload.php';

use Bazzastyle\BazzaBot\Bot;
use Bazzastyle\BazzaBot\Routing\Context;

$bot = Bot::fromEnvFile(__DIR__ . '/.env');

$bot->router->command('start', function (Context $context): void {
    $context->client->sendMessage(chat_id: $context->update->getChatId(), text: 'Hi! I am alive.');
});

$bot->runPolling();   // or handleWebhook(...) — see "Webhook and polling"
```

4. Run it: `php poll.php`, then send `/start` to the bot.

> **Important:** **always** call the generated methods with named arguments (`chat_id: $id, text: 'hi'`). Telegram can reorder parameters between Bot API versions; named arguments are immune to that. See [API and types](api-and-types.md).

## Suggested layout

The package's `examples/` folder is a complete bot you can copy:

```
mybot/
├── .env                      # configuration and secrets (never in the webroot or VCS)
├── bootstrap.php             # builds $bot and loads the handlers
├── webhook.php               # HTTP entrypoint (webhook)
├── poll.php                  # CLI entrypoint (long polling)
├── setup.php                 # web page to set/remove the webhook
├── updates/                  # one file per update type
│   ├── message.php           # commands + message fallback
│   ├── callback.php          # callback_data of inline buttons
│   ├── my_chat_member.php
│   └── ...
└── var/                      # logs, polling offset, rate-limit state (writable)
```

`bootstrap.php` automatically loads every file in `updates/` with `glob()`: to handle a new update type just add a file.

```php
<?php
// bootstrap.php
declare(strict_types=1);
require __DIR__ . '/vendor/autoload.php';

use Bazzastyle\BazzaBot\Bot;

// Several bots, same code: ?api=<token> in the webhook URL overrides the .env token
$bot = Bot::fromEnvFile(__DIR__ . '/.env', $_GET['api'] ?? null);

foreach (glob(__DIR__ . '/updates/*.php') ?: [] as $file) {
    require $file;
}

return $bot;
```

```php
<?php
// webhook.php
$bot = require __DIR__ . '/bootstrap.php';

$bot->handleWebhook(
    secretHeader: $_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? null,
    sourceIp: $_SERVER['REMOTE_ADDR'] ?? null,
);
```

```php
#!/usr/bin/env php
<?php
// poll.php
$bot = require __DIR__ . '/bootstrap.php';

echo "Starting polling... CTRL+C to stop\n";
$bot->runPolling(__DIR__ . '/var/polling.offset');
```

## Using it piece by piece

`Bot::fromEnvFile()` is convenient but not mandatory. You can assemble only what you need:

```php
use Bazzastyle\BazzaBot\Http\TelegramClient;
use Bazzastyle\BazzaBot\RateLimit\TelegramRateLimiter;

$client = new TelegramClient(
    token: '123456:ABC...',
    rateLimiter: new TelegramRateLimiter(globalPerSecond: 30, chatPerSecond: 1, groupPerMinute: 20),
);

$client->sendMessage(chat_id: 123456789, text: 'Hello from the standalone client');
```
