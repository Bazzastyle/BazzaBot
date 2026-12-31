# BazzaBot — Documentazione

**BazzaBot** (`bazzastyle/bazzabot`) è un framework PHP OOP puro per costruire bot Telegram con le [Bot API](https://core.telegram.org/bots/api). Non ha dipendenze runtime oltre alle estensioni native di PHP (`curl`, `json`, `mbstring`, `PDO`) e a `psr/log` (solo interfacce). La concorrenza è gestita con `curl_multi` nativo, senza event loop esterni.

| | |
|---|---|
| **Versione documentata** | 4.3.9 (30 dicembre 2026) |
| **Telegram Bot API** | 10.5 (22 novembre 2026) |
| **PHP** | ^8.2 (testato 8.2 – 8.5) |
| **Namespace** | `Bazzastyle\BazzaBot\` |
| **Licenza** | MIT |

## Perché BazzaBot

- **Copertura completa dell'API**: tutti i 194 metodi della Bot API sono metodi PHP tipizzati, generati dalla specifica ufficiale e rigenerabili con un solo comando.
- **Tipi Telegram come oggetti PHP**: 425 classi/interfacce in `src/Types/` (`InlineKeyboardMarkup`, `ReplyParameters`, `ChatPermissions`, …), `readonly` e `JsonSerializable`.
- **Risposte tipizzate**: `->value()` restituisce `Message`, `list<ChatMember>`, `bool`… invece di `stdClass`.
- **Routing**: comandi con prefissi configurabili (`/`, `.`, `#`…), `callback_data` esatti o a pattern, un handler per tipo di update, listener multipli, middleware a cipolla.
- **Webhook e long polling** con gli stessi handler: cambia solo l'entrypoint.
- **Affidabilità**: rate limiter a token bucket conforme ai limiti Telegram (anche condiviso tra processi), retry su errori di rete/5xx/429, deduplicazione degli update, limite alle riconsegne dei webhook.
- **Sicurezza**: `hash_equals()` sul secret token, allowlist IP opzionale, prepared statement ovunque, segreti solo da `.env`, il token non finisce mai nei log.
- **Database**: wrapper PDO per mysql, pgsql e sqlite con rilevamento del driver a runtime.
- **Qualità**: PHPStan livello 8, copertura ≈ 97%, mutation testing (MSI ≈ 92%), test contro un finto server Telegram e una suite *Live* opzionale.

## Un bot in 10 righe

```php
<?php
require __DIR__ . '/vendor/autoload.php';

use Bazzastyle\BazzaBot\Bot;
use Bazzastyle\BazzaBot\Routing\Context;

$bot = Bot::fromEnvFile(__DIR__ . '/.env');

$bot->router->command('start', function (Context $context): void {
    $context->client->sendMessage(chat_id: $context->update->getChatId(), text: 'Ciao! Sono vivo.');
});

// Webhook:      $bot->handleWebhook(secretHeader: ..., sourceIp: ...);
// Long polling: $bot->runPolling();
```

## Come è organizzata questa documentazione

<div class="cards">
<a href="installation.html"><b>Installazione e quick start</b>Composer, requisiti, primo bot, struttura consigliata del progetto.</a>
<a href="configuration.html"><b>Configurazione</b>Tutte le variabili <code>.env</code> e la classe <code>Config</code>.</a>
<a href="routing.html"><b>Routing e handler</b>Comandi, callback, middleware, tipi di update, admin.</a>
<a href="webhook.html"><b>Webhook e polling</b>Setup, più bot con lo stesso codice, idempotenza.</a>
<a href="api-types.html"><b>API e tipi</b>Metodi generati, tipi, risposte tipizzate, upload.</a>
<a href="reliability.html"><b>Affidabilità e limiti</b>Rate limit, broadcast, retry, log.</a>
<a href="database.html"><b>Database</b>Wrapper PDO.</a>
<a href="testing.html"><b>Test e qualità</b>FakeTelegram, CI, mutation testing.</a>
<a href="reference.html"><b>Riferimento classi</b>API pubblica, eccezioni, enum.</a>
<a href="project.html"><b>Versioni e sicurezza</b>SemVer, changelog, policy di sicurezza, scelte di design.</a>
</div>

## Architettura in breve

```
                 ┌────────────── Bot::fromEnvFile() ──────────────┐
 .env ─► Config ─┤ FileLogger / TelegramLogHandler ─► MultiLogger │
                 │ RateLimiter (memory | file)                    │
                 │ TelegramClient (curl, retry, GeneratedMethods) │
                 │ Router (+ Context, middleware)                 │
                 │ Connection (PDO, opzionale)  ·  AdminList      │
                 └────────────────────────────────────────────────┘
   Telegram ──► handleWebhook() ─┐
                                 ├─► Router::dispatch(Context) ─► i tuoi handler ─► $context->client->metodo()
   Telegram ◄── runPolling()  ───┘
```

`Bot` è solo una **facciata di comodo**: ogni pezzo (`Config`, `Router`, `TelegramClient`, `Connection`, rate limiter, logger…) resta istanziabile e usabile da solo, senza container di dependency injection.

> **Nota:** le pagine di questa documentazione sono disponibili in italiano e in inglese: usa il pulsante in alto a destra per cambiare lingua senza perdere la pagina corrente.
