[← README](../README.md) · 🇮🇹 Italiano · [🇬🇧 English](en/webhook.md)

# Webhook e polling

## Pagina web di setup del webhook

`examples/setup.php` è una pagina web (Bootstrap + select2, nessuna dipendenza server-side
extra) per impostare/rimuovere il webhook del bot configurato in `examples/.env` (stesso file
usato da `bootstrap.php`) — **un bot alla volta**, non è pensata per gestire più token dallo
stesso codice sorgente:

1. Copia `examples/.env.example` in `examples/.env` (se non l'hai già fatto per `bootstrap.php`).
2. Apri `setup.php` nel browser: precompila token/URL/secret da `examples/.env` e mostra lo
   stato attuale del webhook (URL registrato, aggiornamenti in coda, ultimo errore). Il token
   può comunque essere sovrascritto a mano nel form (es. per una prova al volo).
3. Imposta URL, certificato (opzionale, per self-signed), IP, max connections, i tipi di update
   da ricevere e un secret token, poi premi "Imposta" (o "Rimuovi" per cancellare il webhook).

La pagina usa `TelegramClient::setWebhook()`/`deleteWebhook()`/`getWebhookInfo()` (le stesse
classi del framework, non un client HTTP separato).

Per configurare **più bot** che condividono lo stesso `webhook.php` (vedi la sezione successiva
[Più bot, stesso codice](#più-bot-stesso-codice-un-solo-webhookphp-condiviso)), usa questa pagina una volta per ciascun token, impostando come URL
`.../webhook.php?api=<token del bot>` — la pagina in sé resta a singolo bot, cambia solo l'URL
che scrivi nel campo "URL".

> Sicurezza: chiunque acceda a questa pagina può cambiare il webhook del bot configurato in
> `examples/.env`. Non esporla pubblicamente senza protezione — imposta la variabile d'ambiente
> `SETUP_ACCESS_TOKEN` per richiedere `?access_token=...` a ogni richiesta, oppure limita
> l'accesso via webserver/IP, oppure cancella il file dopo l'uso.

## Più bot, stesso codice (un solo webhook.php condiviso)

Il framework supporta il caso di **un solo `webhook.php` deployato una volta sola**, che serve N
bot distinti, distinguendoli in base al token passato nell'URL del webhook — basta leggere
`$_GET['api']` nell'entrypoint (vedi `examples/bootstrap.php`).

Come funziona:

1. Un solo `.env` condiviso contiene la configurazione comune a tutti i bot (secret token,
   database, rate limit, prefissi comandi, ...) e **lascia `TELEGRAM_BOT_TOKEN` vuoto**.
2. Per ogni bot, imposti il webhook su Telegram puntando allo stesso file, con il token di
   quel bot in query string: `https://tuohost/webhook.php?api=<token-del-bot>` (puoi farlo con
   `examples/setup.php`: scrivi questo URL nel campo "URL").
3. `Bot::fromEnvFile()` accetta un secondo parametro opzionale, il token da usare al posto di
   quello nel `.env`; `examples/bootstrap.php` lo passa già in automatico da `$_GET['api']`:

```php
// examples/bootstrap.php
$bot = Bot::fromEnvFile(__DIR__ . '/.env', $_GET['api'] ?? null);
```

Quando Telegram chiama `webhook.php?api=<token-del-bot>`, quel token viene usato per costruire
il `TelegramClient` di quella singola richiesta (quindi le risposte del bot arrivano dal bot
giusto), mentre secret token, database, rate limit e logging restano quelli del `.env`
condiviso. In modalità polling (`poll.php`, CLI) `$_GET` è sempre vuoto: il token torna a essere
quello del `.env`, senza bisogno di alcuna modifica.

> Sicurezza: il secret token del webhook (`TELEGRAM_WEBHOOK_SECRET`, verificato con
> `hash_equals()` indipendentemente da `?api=`) resta l'unica vera barriera di accesso — deve
> essere lo stesso per tutti i bot che condividono il `.env`, impostato allo stesso modo quando
> configuri ciascun webhook. Il valore di `?api=` non viene validato contro nulla: serve solo a
> scegliere quale token usare per rispondere, non a autorizzare la richiesta.

## Update che falliscono nel webhook

Se un handler lancia un'eccezione, `handleWebhook()` risponde 500 e Telegram **riconsegna lo stesso update**: utile per
un guasto momentaneo (database giù per un secondo), ma un update che fa fallire sempre il codice si ripeterebbe
all'infinito. `WEBHOOK_MAX_RETRIES` (default `3`) limita le riconsegne: finché il budget non è esaurito si risponde 500,
poi l'update viene scritto nel log come scartato (livello `critical`) e confermato con 200.

| `WEBHOOK_MAX_RETRIES` | Comportamento |
|---|---|
| `3` (default) | fino a 3 riconsegne, poi scarta |
| `0` | nessuna riconsegna: scarta al primo errore |
| `-1` | illimitate (comportamento precedente) |

I contatori sono piccoli file in `<cartella di APP_LOG_PATH>/webhook_failures_<id-bot>/`, condivisi tra i processi e
ripuliti dopo 24 ore; si azzerano appena l'update riesce. Se la cartella non è scrivibile il limite viene disattivato
con un warning nel log invece di fermare il webhook. `handleWebhook()` restituisce lo status HTTP inviato. Fuori da
`Bot` si usa passando un `Webhook\FailureTracker` al costruttore di `WebhookHandler`.

In polling un update il cui handler fallisce viene scritto nel log (con il suo `update_id`) e saltato.

## Idempotenza del webhook

Telegram può consegnare due volte lo stesso `update_id` (un tentativo dopo una risposta lenta, due consegne in parallelo).
Con `WEBHOOK_DEDUP_TTL` (default 21600 secondi, `0` disattiva) un update già gestito, o in corso di gestione in un altro
processo, viene confermato con 200 **senza eseguire alcun handler**. Lo stato è in piccoli file con `flock`
(`webhook_updates_<bot>/`), condivisi tra i processi PHP-FPM.

- Un update il cui handler lancia un'eccezione **non** viene marcato come gestito: la riconsegna che Telegram chiede (500) viene
  eseguita. Lo diventa quando ha successo, oppure quando esaurisce il budget di `WEBHOOK_MAX_RETRIES` e viene scartato.
- Se il processo muore a metà (errore fatale, timeout) il claim viene rilasciato dalla funzione di shutdown; se muore
  senza poterlo fare (`kill -9`, memoria esaurita) il claim scade dopo 60 secondi.
- Se lo stato non si può leggere o scrivere l'update passa comunque: meglio gestirlo due volte che perderlo.
- Il polling non ne ha bisogno: l'offset di `getUpdates` evita già le ripetizioni.
