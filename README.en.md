# BazzaBot

[![API](https://img.shields.io/badge/Telegram%20Bot%20API-10.5%09--%20November%2022,%202026-28a8ea.svg?logo=telegram)](https://core.telegram.org/bots/api)

[![Licenza](https://img.shields.io/github/license/Bazzastyle/BazzaBot)](LICENSE)
[![Ultimo commit](https://img.shields.io/github/last-commit/Bazzastyle/BazzaBot)](https://github.com/Bazzastyle/BazzaBot/commits/master)
[![Issue aperte](https://img.shields.io/github/issues/Bazzastyle/BazzaBot)](https://github.com/Bazzastyle/BazzaBot/issues)
[![Stelle](https://img.shields.io/github/stars/Bazzastyle/BazzaBot?style=flat)](https://github.com/Bazzastyle/BazzaBot/stargazers)
[![GitHub Pull Requests](https://img.shields.io/github/issues-pr/bazzastyle/bazzabot)](https://github.com/bazzastyle/bazzabot/pulls)

[![Live](https://github.com/Bazzastyle/BazzaBot/actions/workflows/live.yml/badge.svg)](https://github.com/Bazzastyle/BazzaBot/actions/workflows/live.yml)
[![Mutation](https://github.com/Bazzastyle/BazzaBot/actions/workflows/mutation.yml/badge.svg)](https://github.com/Bazzastyle/BazzaBot/actions/workflows/mutation.yml)
[![Pages](https://github.com/Bazzastyle/BazzaBot/actions/workflows/pages.yml/badge.svg)](https://github.com/Bazzastyle/BazzaBot/actions/workflows/pages.yml)
[![Rigenerazione API](https://github.com/Bazzastyle/BazzaBot/actions/workflows/regenerate-api.yml/badge.svg)](https://github.com/Bazzastyle/BazzaBot/actions/workflows/regenerate-api.yml)
[![Tests](https://github.com/Bazzastyle/BazzaBot/actions/workflows/tests.yml/badge.svg?branch=master)](https://github.com/Bazzastyle/BazzaBot/actions/workflows/tests.yml)

[![Packagist Downloads](https://img.shields.io/packagist/dm/bazzastyle/bazzabot)](https://packagist.org/packages/bazzastyle/bazzabot)
[![Scaricamenti](https://img.shields.io/packagist/dt/bazzastyle/bazzabot)](https://packagist.org/packages/bazzastyle/bazzabot/stats)
[![Ultima versione](https://img.shields.io/packagist/v/bazzastyle/bazzabot?logo=packagist)](https://packagist.org/packages/bazzastyle/bazzabot)
[![PHP](https://img.shields.io/packagist/dependency-v/bazzastyle/bazzabot/php?logo=php)](composer.json)

[![Copertura](https://codecov.io/gh/Bazzastyle/BazzaBot/graph/badge.svg)](https://codecov.io/gh/Bazzastyle/BazzaBot)
[![Maintainability](https://qlty.sh/gh/Bazzastyle/projects/BazzaBot/maintainability.svg)](https://qlty.sh/gh/Bazzastyle/projects/BazzaBot)
[![Code Coverage](https://qlty.sh/gh/Bazzastyle/projects/BazzaBot/coverage.svg)](https://qlty.sh/gh/Bazzastyle/projects/BazzaBot)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%208-brightgreen)](phpstan.neon)
[![Mutation testing badge](https://img.shields.io/endpoint?style=flat-square&url=https%3A%2F%2Fbadge-api.stryker-mutator.io%2Fgithub.com%2FBazzastyle%2FBazzaBot%2Fmaster)](https://dashboard.stryker-mutator.io/reports/github.com/Bazzastyle/BazzaBot/master)

[![Plumb score](https://plumbphp.dev/badges/bazzastyle/bazzabot/composite.svg)](https://plumbphp.dev/packages/bazzastyle/bazzabot)
[![Plumb security score](https://plumbphp.dev/badges/bazzastyle/bazzabot/security.svg)](https://plumbphp.dev/packages/bazzastyle/bazzabot)
[![Plumb maintenance score](https://plumbphp.dev/badges/bazzastyle/bazzabot/maintenance.svg)](https://plumbphp.dev/packages/bazzastyle/bazzabot)
[![Plumb ecosystem score](https://plumbphp.dev/badges/bazzastyle/bazzabot/ecosystem.svg)](https://plumbphp.dev/packages/bazzastyle/bazzabot)
[![Scanned by Plumb](https://plumbphp.dev/badges/bazzastyle/bazzabot/scanned.svg)](https://plumbphp.dev/packages/bazzastyle/bazzabot)

[🇮🇹 Italiano](README.md) · 🇬🇧 English

Pure OOP PHP framework for building Telegram bots with the [Bot API](https://core.telegram.org/bots/api).
No runtime dependencies other than the native PHP extensions (`curl`, `json`, `mbstring`, `PDO`) and
`psr/log` (interfaces only). Concurrency through native `curl_multi`, no external event loop.

## Contents

- [Features](#features)
- [Versions](#versions)
- [Installation](#installation)
- [Quick start](#quick-start)
- [Documentation](#documentation)
- [License](#license)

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
  (see [Rate limit shared across processes](docs/en/reliability.md#rate-limit-shared-across-processes)).
- **Typed responses**: `->value()` on every generated method (`sendMessage()` gives a `Message`, `getChatAdministrators()` a list of `ChatMemberOwner`/`ChatMemberAdministrator`/...), `resultAs()` and the `Update::getMessage()`,
  `getFrom()`, `getChat()` accessors return `Types\*` objects instead of `stdClass` (see [Typed responses](docs/en/api-and-types.md#typed-responses)).
- **Failed updates in the webhook**: Telegram redelivers an update that responds with an error; the number of
  redeliveries is limited (see [Updates that fail in the webhook](docs/en/webhook.md#updates-that-fail-in-the-webhook)).
- **Compatibility guaranteed by tests**: a snapshot of the generated method signatures flags every change that
  would break callers, on every regeneration and in CI (see [Updating methods and types when a new Bot API version is released](docs/en/api-and-types.md#updating-methods-and-types-when-a-new-bot-api-version-is-released)).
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
[VERSIONING.en.md](VERSIONING.en.md). The changes in each version are in [CHANGELOG.en.md](CHANGELOG.en.md).

## Installation

```bash
composer require bazzastyle/bazzabot
```

Or, to develop or extend it locally, as a `path` repository (the framework folder
next to your project):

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

See `examples/` for a complete bot (bootstrap, webhook and polling entrypoints) and `examples/.env.example`
for all the supported configuration variables.

## Documentation

Website (Italian and English): [https://bazzastyle.github.io/BazzaBot/](https://bazzastyle.github.io/BazzaBot/).

| Topic | Contents |
|---|---|
| [Installation and quick start](docs/en/installation.md) | requirements, first bot, suggested project layout, using it piece by piece |
| [Configuration](docs/en/configuration.md) | every `.env` variable, the `Config` class, what `Bot::fromEnvFile()` does |
| [Routing and handlers](docs/en/routing.md) | commands and prefixes, admin-only commands, middleware, one file per update type |
| [Webhook and polling](docs/en/webhook.md) | setup page, several bots with the same code, failed updates, idempotency |
| [Telegram API and types](docs/en/api-and-types.md) | generated methods, Types as objects, typed responses, signature compatibility |
| [Reliability and limits](docs/en/reliability.md) | shared rate limit, broadcast, 5xx errors and migrated groups, log rotation |
| [Database](docs/en/database.md) | PDO wrapper for mysql, pgsql and sqlite |
| [Testing and quality](docs/en/testing.md) | testing your handlers without a network, continuous integration, coverage |
| [Class reference](docs/en/reference.md) | public API, exceptions, regeneration tooling |
| [Design notes](docs/en/design-notes.md) | the design choices, why, and the security checklist |

## License

MIT: see [LICENSE](LICENSE).
