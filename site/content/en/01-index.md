# BazzaBot — Documentation

**BazzaBot** (`bazzastyle/bazzabot`) is a pure OOP PHP framework for building Telegram bots with the [Bot API](https://core.telegram.org/bots/api). It has no runtime dependencies other than the native PHP extensions (`curl`, `json`, `mbstring`, `PDO`) and `psr/log` (interfaces only). Concurrency is handled by native `curl_multi`, with no external event loop.

| | |
|---|---|
| **Documented version** | 4.3.9 (December 30, 2026) |
| **Telegram Bot API** | 10.5 (November 22, 2026) |
| **PHP** | ^8.2 (tested on 8.2 – 8.5) |
| **Namespace** | `Bazzastyle\BazzaBot\` |
| **License** | MIT |

## Why BazzaBot

- **Complete API coverage**: all 194 Bot API methods are typed PHP methods, generated from the official spec and regenerable with a single command.
- **Telegram types as PHP objects**: 425 classes/interfaces in `src/Types/` (`InlineKeyboardMarkup`, `ReplyParameters`, `ChatPermissions`, …), `readonly` and `JsonSerializable`.
- **Typed responses**: `->value()` returns `Message`, `list<ChatMember>`, `bool`… instead of `stdClass`.
- **Routing**: commands with configurable prefixes (`/`, `.`, `#`…), exact or pattern `callback_data`, one handler per update type, multiple listeners, onion middleware.
- **Webhook and long polling** with the same handlers: only the entrypoint changes.
- **Reliability**: token-bucket rate limiter compliant with Telegram limits (also shared across processes), retries on network/5xx/429 errors, update deduplication, a cap on webhook redeliveries.
- **Security**: `hash_equals()` on the secret token, optional IP allowlist, prepared statements everywhere, secrets only from `.env`, the token never reaches the logs.
- **Database**: PDO wrapper for mysql, pgsql and sqlite with runtime driver detection.
- **Quality**: PHPStan level 8, ≈ 97% coverage, mutation testing (MSI ≈ 92%), tests against a fake Telegram server and an optional *Live* suite.

## A bot in 10 lines

```php
<?php
require __DIR__ . '/vendor/autoload.php';

use Bazzastyle\BazzaBot\Bot;
use Bazzastyle\BazzaBot\Routing\Context;

$bot = Bot::fromEnvFile(__DIR__ . '/.env');

$bot->router->command('start', function (Context $context): void {
    $context->client->sendMessage(chat_id: $context->update->getChatId(), text: 'Hi! I am alive.');
});

// Webhook:      $bot->handleWebhook(secretHeader: ..., sourceIp: ...);
// Long polling: $bot->runPolling();
```

## How this documentation is organized

<div class="cards">
<a href="installation.html"><b>Installation and quick start</b>Composer, requirements, first bot, suggested project layout.</a>
<a href="configuration.html"><b>Configuration</b>Every <code>.env</code> variable and the <code>Config</code> class.</a>
<a href="routing.html"><b>Routing and handlers</b>Commands, callbacks, middleware, update types, admins.</a>
<a href="webhook.html"><b>Webhook and polling</b>Setup, several bots on one codebase, idempotency.</a>
<a href="api-types.html"><b>API and types</b>Generated methods, types, typed responses, uploads.</a>
<a href="reliability.html"><b>Reliability and limits</b>Rate limit, broadcast, retries, logs.</a>
<a href="database.html"><b>Database</b>PDO wrapper.</a>
<a href="testing.html"><b>Testing and quality</b>FakeTelegram, CI, mutation testing.</a>
<a href="reference.html"><b>Class reference</b>Public API, exceptions, enums.</a>
<a href="project.html"><b>Versions and security</b>SemVer, changelog, security policy, design notes.</a>
</div>

## Architecture at a glance

```
                 ┌────────────── Bot::fromEnvFile() ──────────────┐
 .env ─► Config ─┤ FileLogger / TelegramLogHandler ─► MultiLogger │
                 │ RateLimiter (memory | file)                    │
                 │ TelegramClient (curl, retry, GeneratedMethods) │
                 │ Router (+ Context, middleware)                 │
                 │ Connection (PDO, optional)  ·  AdminList       │
                 └────────────────────────────────────────────────┘
   Telegram ──► handleWebhook() ─┐
                                 ├─► Router::dispatch(Context) ─► your handlers ─► $context->client->method()
   Telegram ◄── runPolling()  ───┘
```

`Bot` is just a **convenience facade**: every piece (`Config`, `Router`, `TelegramClient`, `Connection`, rate limiter, logger…) stays instantiable and usable on its own, with no dependency-injection container.

> **Note:** these pages are available in Italian and English: use the button at the top right to switch language without leaving the current page.
