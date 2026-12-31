[← README](../README.md) · 🇮🇹 Italiano · [🇬🇧 English](en/reliability.md)

# Affidabilità e limiti

## Rate limit

Il rate limiter è un **token bucket** conforme ai [limiti Telegram](https://core.telegram.org/bots/faq#my-bot-is-hitting-limits-how-do-i-avoid-this) e viene applicato automaticamente a ogni chiamata, singola o concorrente:

| Limite | Default | Variabile |
|---|---|---|
| globale | 30 messaggi/secondo | `RATE_LIMIT_GLOBAL_PER_SECOND` |
| per chat | 1 messaggio/secondo | `RATE_LIMIT_CHAT_PER_SECOND` |
| per gruppo | 20 messaggi/minuto | `RATE_LIMIT_GROUP_PER_MINUTE` |

Le risposte 429 sono gestite automaticamente: il client rispetta `retry_after` e il limiter blocca la chat interessata. Implementa `RateLimit\RateLimiterInterface` (`acquire()`, `onResponse()`) se vuoi un limiter tuo.

### Rate limit condiviso tra processi

Con webhook + PHP-FPM ogni richiesta è un processo nuovo: i bucket in memoria ripartirebbero sempre pieni e i limiti non reggerebbero tra richieste concorrenti. Con `RATE_LIMIT_STORAGE=file` lo stato (bucket globale, per chat, per gruppo e le penalità 429) vive in un file JSON protetto da `flock`, comune a tutti i processi:

```
RATE_LIMIT_STORAGE=file
# facoltativo; default: <cartella di APP_LOG_PATH>/rate_limit_<id-bot>.json
RATE_LIMIT_STORAGE_PATH=/var/www/bots/MioBot/var/rate_limit.json
```

Il file è per bot (i limiti sono per token): bot diversi che condividono lo stesso `.env` usano file diversi, nominati con un hash del token (mai il token). Contiene solo le chat attive di recente. Se il file non si può leggere o bloccare a runtime la richiesta passa senza attendere: la rete di sicurezza resta la gestione dei 429 in `TelegramClient`. Il default resta `memory` (corretto per il polling, nessun cambiamento per chi non imposta nulla).

## Broadcast concorrente

`broadcast()` invia lo stesso metodo a molte chat in parallelo con `curl_multi`, rispettando il rate limiter:

```php
foreach ($bot->client->broadcast('sendMessage', $chatIds, ['text' => 'Novità!']) as $chatId => $response) {
    if (!$response->ok) {
        $bot->logger->warning('Invio fallito', ['chat_id' => $chatId, 'description' => $response->description]);
    }
}
```

Per richieste eterogenee usa `callMany()`: riceve un array indicizzato da un id logico e restituisce le risposte con le stesse chiavi.

```php
$responses = $bot->client->callMany([
    'a' => ['method' => 'sendMessage', 'params' => ['chat_id' => 111, 'text' => 'Ciao A']],
    'b' => ['method' => 'sendPhoto',   'params' => ['chat_id' => 222, 'photo' => 'https://example.com/p.jpg']],
]);
$responses['a']->ok;
```

## Errori Telegram: 5xx, gruppi migrati, utenti che bloccano il bot

- **5xx**: `TelegramClient::call()` riprova anche le risposte 5xx (stesso budget `maxRetries` degli errori di rete, attesa 0,5 s × tentativo), comprese quelle di un proxy con corpo HTML. Esaurito il budget restituisce la risposta fallita. Si disattiva con `TELEGRAM_RETRY_SERVER_ERRORS=false`. Attenzione: un 502/504 può nascondere un messaggio già consegnato, che in quel caso viene inviato due volte.
  Lo stesso vale per `callMany()` e `broadcast()`: a ogni giro vengono rinviate **solo** le richieste fallite (mai quelle riuscite o con un errore 4xx definitivo), con lo stesso budget `maxRetries`: errori di rete (attesa 0,2 s × tentativo), 5xx (0,5 s × tentativo, disattivabili come sopra) e 429 (il client attende `retry_after`: per le richieste con una chat se ne occupa il rate limiter, per le altre il client). Una richiesta che fallisce ancora dopo l'ultimo giro viene restituita come risposta fallita, mai lanciata come eccezione. Anche qui un timeout può nascondere una richiesta in realtà eseguita.
- **Gruppo trasformato in supergruppo**: Telegram risponde 400 con `parameters.migrate_to_chat_id`. Registra un listener e `call()` ripete la richiesta (una volta) sul nuovo id:

```php
$bot->client->onChatMigrated(function (int|string $old, int $new): void {
    // aggiorna il database: il vecchio id non è più valido
});
```

  Senza listener la risposta fallita viene restituita invariata (`$response->getMigrateToChatId()`). `callMany()` e `broadcast()` notificano il listener ma non rinviano il messaggio.
- **Destinatario irraggiungibile** (utente che ha bloccato il bot, utente disattivato, bot rimosso dal gruppo, chat inesistente): `onRecipientUnreachable()` viene chiamato da `call()`, `callMany()` e `broadcast()`, e sulla risposta ci sono `isBotBlocked()`, `isChatUnavailable()` e `isRecipientUnreachable()`. Un listener che lancia un'eccezione viene loggato e ignorato.

```php
$bot->client->onRecipientUnreachable(function (int|string $chatId, \Bazzastyle\BazzaBot\Http\TelegramResponse $r): void {
    // segna la chat come inattiva ed escludila dai prossimi invii
});
```

### Parametri del client

Quando costruisci `TelegramClient` a mano (o per capire i default di `Bot`):

| Parametro | Default | Significato |
|---|---|---|
| `timeoutSeconds` | `30` | timeout totale di una richiesta |
| `connectTimeoutSeconds` | `10` | timeout di connessione |
| `maxRetries` | `2` | tentativi dopo errore di rete, 5xx o 429 |
| `retryServerErrors` | `true` | ritenta i 5xx |
| `apiEndpoint` | `https://api.telegram.org/bot` | base URL |
| `transport` | cURL | `HttpTransport` alternativo (es. `Testing\FakeTransport`) |

Il client **non scrive mai l'URL completo nei log**, perché contiene il token del bot.

## Logging

I log seguono [PSR-3](https://www.php-fig.org/psr/psr-3/): `$bot->logger` è un `LoggerInterface` qualsiasi. `Bot::fromEnvFile()` lo costruisce come `MultiLogger` di:

- **`FileLogger`**: scrive su file con `flock` (sicuro con più processi), livello `info` (o `debug` con `APP_DEBUG=true`).
- **`TelegramLogHandler`** (solo se `TELEGRAM_LOG_CHAT_ID` è impostato): invia a una chat Telegram i messaggi di livello ≥ `TELEGRAM_LOG_LEVEL` (default `critical`), formattati in HTML. Usa un client dedicato collegato solo al logger su file, per evitare che un blackout prolungato di Telegram scateni un ciclo di notifiche fallite che si loggano a vicenda.

```php
$bot->logger->info('Utente {id} registrato', ['id' => 42]);
$bot->logger->critical('Database irraggiungibile', ['exception' => $e]);
```

`LogSupport::sanitizeContext()` rende il contesto serializzabile (eccezioni e oggetti non vengono mai scaricati grezzi in JSON/HTML). Il token del bot non viene comunque mai scritto nei log dal client.

### Rotazione dei log

I log non finiscono più in un unico file che cresce: con `LOG_RETENTION_DAYS` (default **7**) ogni giorno ha il suo file, `var/bot-2026-12-29.log` per `APP_LOG_PATH=var/bot.log`, e i file più vecchi di quei giorni (oggi compreso) vengono cancellati.

```dotenv
APP_LOG_PATH=var/bot.log
LOG_RETENTION_DAYS=7   # 0 = nessuna rotazione: un solo file var/bot.log, come prima
```

- Non c'è nessun `rename`: ogni processo (PHP-FPM o CLI) calcola il nome del file di oggi e lo scrive con `flock`, quindi più processi insieme non si pestano i piedi. La pulizia avviene quando un processo crea il file di un nuovo giorno.
- Vengono cancellati solo i file chiamati esattamente `nome-AAAA-MM-GG.estensione`, datati dal nome e non dalla data di modifica. Il vecchio `var/bot.log` (e qualunque altro file) non viene mai toccato: dopo l'aggiornamento resta lì e puoi cancellarlo a mano.
- Il giorno cambia secondo il fuso orario di PHP, lo stesso che compare nelle righe di log.
- Se la CLI gira con un utente diverso da PHP-FPM, chi scrive per primo in un dato giorno crea il file con i propri permessi: tieni la cartella dei log scrivibile da entrambi (stesso utente, o un gruppo comune con `chmod g+ws`), altrimenti l'altro non può scrivere e le righe vanno perse in silenzio.
- Usando `FileLogger` direttamente: `new FileLogger($path, 'bot', 'info', retentionDays: 7)`; il default è 0 (nessuna rotazione).
