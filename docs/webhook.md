[← README](../README.md) · 🇮🇹 Italiano · [🇬🇧 English](en/webhook.md)

# Webhook e polling

Gli stessi handler funzionano in entrambe le modalità: cambia solo l'entrypoint.

| | Webhook | Long polling |
|---|---|---|
| Entrypoint | `webhook.php` (HTTP, PHP-FPM) | `poll.php` (CLI, processo persistente) |
| Chiamata | `$bot->handleWebhook(...)` | `$bot->runPolling(...)` |
| Rate limit consigliato | `RATE_LIMIT_STORAGE=file` | `memory` (default) |
| Deduplicazione / limite riconsegne | sì (`WEBHOOK_DEDUP_TTL`, `WEBHOOK_MAX_RETRIES`) | non serve: l'offset di `getUpdates` evita le ripetizioni |
| Autenticazione | secret token + IP allowlist opzionale | non applicabile |

## Webhook: `handleWebhook()`

```php
$status = $bot->handleWebhook(
    rawBody: null,                                              // default: php://input
    secretHeader: $_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? null,
    sourceIp: $_SERVER['REMOTE_ADDR'] ?? null,                  // usato solo se TELEGRAM_ALLOWED_IP_CHECK=true
);
```

Restituisce lo **status HTTP inviato**. Il flusso è:

1. Valida il secret token (`hash_equals()`, tempo costante) e, se abilitata, l'IP sorgente → **401** se non valido.
2. Corpo vuoto o JSON non valido → **400**.
3. Se l'`update_id` è già stato gestito (o è in corso in un altro processo) → **200** senza eseguire handler.
4. Esegue `Router::dispatch()`. Successo → **200**.
5. Un'eccezione in un handler → **500** (Telegram riconsegna l'update) finché non si esaurisce `WEBHOOK_MAX_RETRIES`; poi l'update viene scartato con un log `critical` e confermato con **200**.

Non espone mai i dettagli degli errori interni nella risposta.

> **Sicurezza:** l'IP sorgente va passato esplicitamente e mai letto in automatico da header falsificabili (`X-Forwarded-For`). Se sei dietro Cloudflare usa `HTTP_CF_CONNECTING_IP`, altrimenti `REMOTE_ADDR`. L'allowlist copre gli intervalli IPv4 ufficiali di Telegram (`149.154.160.0/20`, `91.108.4.0/22`).

### Pagina web di setup (`examples/setup.php`)

`examples/setup.php` è una pagina web (Bootstrap + select2, nessuna dipendenza lato server) per impostare o rimuovere il webhook del bot configurato in `examples/.env` — **un bot per volta**.

1. Copia `examples/.env.example` in `examples/.env` (se non l'hai già fatto per `bootstrap.php`).
2. Apri `setup.php` nel browser: precompila token/URL/secret dal `.env` e mostra lo stato attuale del webhook (URL registrato, update in coda, ultimo errore). Il token si può sovrascrivere a mano nel form.
3. Imposta URL, certificato (opzionale, per i self-signed), IP, connessioni massime, i tipi di update da ricevere e un secret token, poi premi "Imposta" (o "Rimuovi").

La pagina usa `TelegramClient::setWebhook()`, `deleteWebhook()` e `getWebhookInfo()` — le stesse classi del framework.

> **Sicurezza:** chiunque raggiunga questa pagina può cambiare il webhook del bot. Non esporla senza protezione: imposta la variabile d'ambiente `SETUP_ACCESS_TOKEN` per richiedere `?access_token=...` a ogni richiesta, limita l'accesso dal webserver/IP, oppure cancella il file dopo l'uso.

Puoi anche impostarlo da codice:

```php
$bot->client->setWebhook(
    url: 'https://example.com/webhook.php',
    secret_token: $bot->config->getString('TELEGRAM_WEBHOOK_SECRET'),
    allowed_updates: ['message', 'callback_query', 'my_chat_member'],
    max_connections: 40,
);
```

## Più bot, stesso codice (un unico `webhook.php`)

Il framework supporta il caso di **un solo `webhook.php`** installato una volta e usato da N bot distinti, riconosciuti dal token passato nell'URL del webhook (`$_GET['api']`).

1. Un unico `.env` condiviso contiene la configurazione comune (secret token, database, rate limit, prefissi…) e **lascia vuoto `TELEGRAM_BOT_TOKEN`**.
2. Per ogni bot imposti il webhook sullo stesso file con il token nella query string: `https://tuohost/webhook.php?api=<token-del-bot>` (puoi farlo con `examples/setup.php`, scrivendo questo URL nel campo "URL").
3. `Bot::fromEnvFile()` accetta un secondo parametro opzionale, il token da usare al posto di quello del `.env`; `examples/bootstrap.php` lo passa già da `$_GET['api']`:

```php
$bot = Bot::fromEnvFile(__DIR__ . '/.env', $_GET['api'] ?? null);
```

Quando Telegram chiama `webhook.php?api=<token>`, quel token costruisce il `TelegramClient` della singola richiesta (le risposte partono dal bot giusto), mentre secret token, database, rate limit e log restano quelli del `.env` condiviso. In polling (`poll.php`, CLI) `$_GET` è sempre vuoto e si usa il token del `.env`.

> **Sicurezza:** il secret token (`TELEGRAM_WEBHOOK_SECRET`, verificato con `hash_equals()` indipendentemente da `?api=`) resta l'unica vera barriera: deve essere lo stesso per tutti i bot che condividono il `.env`. Il valore di `?api=` non viene validato: serve solo a scegliere con quale token rispondere, non ad autorizzare la richiesta.

## Update che falliscono nel webhook

Se un handler lancia un'eccezione, `handleWebhook()` risponde 500 e Telegram **riconsegna lo stesso update**: utile per un guasto momentaneo (database giù per un secondo), ma un update che manda sempre in errore il codice si ripeterebbe all'infinito. `WEBHOOK_MAX_RETRIES` (default `3`) limita le riconsegne: finché il budget non è esaurito risponde 500, poi scrive l'update nel log come scartato (livello `critical`) e lo conferma con 200.

| `WEBHOOK_MAX_RETRIES` | Comportamento |
|---|---|
| `3` (default) | fino a 3 riconsegne, poi scarta |
| `0` | nessuna riconsegna: scarta al primo errore |
| `-1` | illimitate (comportamento precedente) |

I contatori sono piccoli file in `<cartella di APP_LOG_PATH>/webhook_failures_<id-bot>/`, condivisi tra processi e ripuliti dopo 24 ore; si azzerano appena l'update riesce. Se la cartella non è scrivibile il limite viene disattivato con un warning nel log invece di fermare il webhook. Fuori da `Bot` si usa passando un `Webhook\FailureTracker` al costruttore di `WebhookHandler`.

Nel polling un update il cui handler fallisce viene scritto nel log (con il suo `update_id`) e saltato.

## Idempotenza del webhook

Telegram può consegnare due volte lo stesso `update_id` (un tentativo dopo una risposta lenta, due consegne in parallelo). Con `WEBHOOK_DEDUP_TTL` (default 21600 secondi, `0` disattiva) un update già gestito, o in corso in un altro processo, viene confermato con 200 **senza eseguire alcun handler**. Lo stato è in piccoli file con `flock` (`webhook_updates_<bot>/`), condivisi tra i processi PHP-FPM.

- Un update il cui handler lancia un'eccezione **non** viene marcato come gestito: la riconsegna richiesta da Telegram (500) viene eseguita. Lo diventa quando riesce, oppure quando esaurisce il budget di `WEBHOOK_MAX_RETRIES` e viene scartato.
- Se il processo muore a metà (errore fatale, timeout) il claim viene rilasciato dalla shutdown function; se muore senza poterlo fare (`kill -9`, memoria esaurita) il claim scade dopo 60 secondi.
- Se lo stato non si può leggere o scrivere l'update passa comunque: meglio gestirlo due volte che perderlo.

## Long polling: `runPolling()`

```php
$bot->runPolling(__DIR__ . '/var/polling.offset');
```

- Chiama `getUpdates` in loop (timeout 30 s, fino a 100 update per volta) e inoltra ogni update allo stesso `Router`.
- L'offset viene salvato su file in modo atomico (file temporaneo + rename) dopo ogni update: un riavvio riparte da dove si era fermato. Senza argomento il file è `polling.offset` accanto al log.
- Con `ext-pcntl` installata, SIGINT/SIGTERM fermano il loop in modo pulito.
- Un handler che lancia un'eccezione viene loggato e l'update saltato; il loop continua.
- Prima di usare il polling elimina un eventuale webhook attivo (`$bot->client->deleteWebhook()`).

Per personalizzare (limite, timeout, `allowed_updates`) costruisci direttamente `Polling\PollingRunner`:

```php
use Bazzastyle\BazzaBot\Polling\PollingRunner;

(new PollingRunner(
    client: $bot->client, router: $bot->router, logger: $bot->logger,
    offsetStoragePath: __DIR__ . '/var/polling.offset',
    limit: 100, timeout: 30, allowedUpdates: ['message', 'callback_query'],
))->run();
```

Per tenerlo sempre acceso usa un gestore di processi (systemd, Supervisor) con riavvio automatico.
