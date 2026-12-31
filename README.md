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

🇮🇹 Italiano · [🇬🇧 English](README.en.md)

Framework PHP OOP puro per costruire bot Telegram con le [Bot API](https://core.telegram.org/bots/api).
Nessuna dipendenza runtime a parte le estensioni PHP native (`curl`, `json`, `mbstring`, `PDO`) e
`psr/log` (sole interfacce). Concorrenza tramite `curl_multi` nativo, nessun event loop esterno.

## Indice

- [Caratteristiche](#caratteristiche)
- [Versioni](#versioni)
- [Installazione](#installazione)
- [Guida rapida](#guida-rapida)
- [Documentazione](#documentazione)
- [Licenza](#licenza)

## Caratteristiche

- **Copertura completa API Telegram**: tutti i 194 metodi delle Bot API (v10.5.0) generati come
  metodi PHP tipizzati (parametri obbligatori/opzionali fedeli alla spec ufficiale), rigenerabili
  in un comando quando Telegram rilascia una nuova versione (vedi `tools/generate-api.php`).
  `call(string $method, array $params)` resta disponibile per i metodi aggiunti da Telegram prima
  dell'ultima rigenerazione.
- **Types Telegram come oggetti PHP**: tutti gli oggetti delle Bot API (`InlineKeyboardMarkup`,
  `ReplyParameters`, `ChatPermissions`, ...) sono classi generate in `src/Types/`, utilizzabili
  direttamente come argomenti dei metodi tipizzati al posto di array associativi grezzi (vedi
  `tools/generate-types.php`).
- **Database**: wrapper PDO per mysql/pgsql/sqlite con rilevamento del driver a runtime
  (fallisce con un errore chiaro se l'estensione non è installata, invece di un errore PDO criptico).
- **Rate limiting**: token bucket conforme ai [limiti Telegram](https://core.telegram.org/bots/faq#my-bot-is-hitting-limits-how-do-i-avoid-this)
  (30 msg/sec globali, 1 msg/sec per chat, 20 msg/min per gruppo), con gestione automatica dei 429.
  In memoria per il polling, oppure su file con lock **condiviso tra tutti i processi** per webhook + PHP-FPM
  (vedi [Rate limit condiviso tra processi](docs/reliability.md#rate-limit-condiviso-tra-processi)).
- **Risposte tipizzate**: `->value()` su ogni metodo generato (`sendMessage()` dà un `Message`, `getChatAdministrators()` una lista di `ChatMemberOwner`/`ChatMemberAdministrator`/...), `resultAs()` e gli accessori `Update::getMessage()`,
  `getFrom()`, `getChat()` restituiscono oggetti `Types\*` invece di `stdClass` (vedi [Risposte tipizzate](docs/api-and-types.md#risposte-tipizzate)).
- **Update falliti nel webhook**: Telegram riconsegna un update che risponde con errore; il numero di
  riconsegne è limitato (vedi [Update che falliscono nel webhook](docs/webhook.md#update-che-falliscono-nel-webhook)).
- **Compatibilità garantita dai test**: uno snapshot delle firme dei metodi generati segnala ogni cambiamento che
  romperebbe i chiamanti, a ogni rigenerazione e in CI (vedi [Aggiornare metodi e types](docs/api-and-types.md#aggiornare-metodi-e-types-quando-esce-una-nuova-versione-delle-bot-api)).
- **Concorrenza**: `CurlMultiPool` per operazioni bulk (broadcast a molte chat) senza dipendenze esterne.
- **Routing**: comandi (con prefisso configurabile: `/`, `.`, `#`, ...), callback_data (esatto o
  pattern), un handler per tipo di update (poll, my_chat_member, inline_query, ...), fallback
  testuale, pipeline di middleware.
- **Webhook e long-polling**: stesso Router/handler applicativo, cambia solo l'entrypoint.
- **Sicurezza**: `hash_equals()` per il secret token webhook, allowlist IP opzionale, prepared
  statement ovunque, segreti solo da `.env`.
- **Logging**: compatibile PSR-3, handler su file e su chat Telegram (per gli errori critici).

## Versioni

Semantic Versioning, con una regola specifica per i metodi generati (usare **sempre argomenti con nome**): vedi
[VERSIONING.md](VERSIONING.md). Le novità di ogni versione sono in [CHANGELOG.md](CHANGELOG.md).

## Installazione

```bash
composer require bazzastyle/bazzabot
```

Oppure, per svilupparlo o estenderlo localmente, come repository di tipo `path` (la cartella del
framework accanto al tuo progetto):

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

## Guida rapida

```php
<?php
require __DIR__ . '/vendor/autoload.php';

use Bazzastyle\BazzaBot\Bot;
use Bazzastyle\BazzaBot\Routing\Context;

$bot = Bot::fromEnvFile(__DIR__ . '/.env');

$bot->router->command('start', function (Context $context): void {
    $context->client->sendMessage(chat_id: $context->update->getChatId(), text: 'Ciao! Sono vivo.');
});

// Webhook: $bot->handleWebhook(secretHeader: ..., sourceIp: ...);
// Long polling: $bot->runPolling();
```

Vedi `examples/` per un bot completo (bootstrap, entrypoint webhook e polling) e `examples/.env.example`
per tutte le variabili di configurazione supportate.

## Documentazione

Sito web (italiano e inglese): [https://bazzastyle.github.io/BazzaBot/](https://bazzastyle.github.io/BazzaBot/).

| Argomento | Contenuto |
|---|---|
| [Installazione e quick start](docs/installation.md) | requisiti, primo bot, struttura consigliata del progetto, uso "pezzo per pezzo" |
| [Configurazione](docs/configuration.md) | tutte le variabili `.env`, la classe `Config`, cosa fa `Bot::fromEnvFile()` |
| [Routing e handler](docs/routing.md) | comandi e prefissi, comandi per amministratori, middleware, un file per ogni tipo di update |
| [Webhook e polling](docs/webhook.md) | pagina di setup, più bot con lo stesso codice, update falliti, idempotenza |
| [API di Telegram e tipi](docs/api-and-types.md) | metodi generati, Types come oggetti, risposte tipizzate, compatibilità delle firme |
| [Affidabilità e limiti](docs/reliability.md) | rate limit condiviso, broadcast, errori 5xx e gruppi migrati, rotazione dei log |
| [Database](docs/database.md) | wrapper PDO per mysql, pgsql e sqlite |
| [Test e qualità](docs/testing.md) | testare i propri handler senza rete, integrazione continua, copertura |
| [Riferimento delle classi](docs/reference.md) | API pubblica, eccezioni, strumenti di rigenerazione |
| [Note di design](docs/design-notes.md) | le scelte di progetto, il perché e la checklist di sicurezza |

## Licenza

MIT: vedi [LICENSE](LICENSE).
