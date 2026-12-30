[← README](../README.md) · 🇮🇹 Italiano · [🇬🇧 English](en/reliability.md)

# Affidabilità e limiti

## Rate limit condiviso tra processi

Con webhook + PHP-FPM ogni richiesta è un processo nuovo: i bucket in memoria ripartirebbero sempre pieni e i limiti
non varrebbero tra richieste concorrenti. Con `RATE_LIMIT_STORAGE=file` lo stato (bucket globale, per chat, per gruppo e
le penalità dei 429) vive in un file JSON protetto da `flock`, comune a tutti i processi:

```
RATE_LIMIT_STORAGE=file
# opzionale; default: <cartella di APP_LOG_PATH>/rate_limit_<id-bot>.json
RATE_LIMIT_STORAGE_PATH=/var/www/bots/MioBot/var/rate_limit.json
```

Il file è per bot (i limiti sono per token): bot diversi che condividono lo stesso `.env` usano file diversi, nominati
con un hash del token (mai il token). Contiene solo le chat attive di recente. Se il file non è leggibile o lockabile a
runtime la richiesta passa senza attesa: la rete di sicurezza resta la gestione dei 429 di `TelegramClient`. Il default
resta `memory` (corretto per il polling, nessuna modifica di comportamento per chi non imposta nulla).

## Broadcast concorrente

```php
foreach ($bot->client->broadcast('sendMessage', $chatIds, ['text' => 'Novità!']) as $chatId => $response) {
    if (!$response->ok) {
        $bot->logger->warning('Invio fallito', ['chat_id' => $chatId, 'description' => $response->description]);
    }
}
```

Il rate limiter è applicato automaticamente sia alle chiamate singole che a quelle concorrenti.

## Rotazione dei log

I log non finiscono più in un solo file che cresce: con `LOG_RETENTION_DAYS` (default **7**) ogni giorno ha il suo file,
`var/bot-2026-12-29.log` per `APP_LOG_PATH=var/bot.log`, e i file più vecchi di quei giorni (oggi compreso) vengono cancellati.

```dotenv
APP_LOG_PATH=var/bot.log
LOG_RETENTION_DAYS=7   # 0 = nessuna rotazione: un solo file var/bot.log, come prima
```

- Non c'è nessun `rename`: ogni processo (PHP-FPM o CLI) calcola il nome del file di oggi e lo scrive con `flock`, quindi
  più processi insieme non si pestano i piedi. La pulizia avviene quando un processo crea il file di un nuovo giorno.
- Si cancellano solo file chiamati esattamente `nome-AAAA-MM-GG.estensione`, datati dal nome e non dalla data di
  modifica. Il vecchio `var/bot.log` (e qualunque altro file) non viene mai toccato: dopo l'aggiornamento resta lì, e
  puoi cancellarlo a mano.
- Il giorno cambia secondo il fuso orario di PHP, lo stesso che compare nelle righe di log.
- Se la CLI gira con un utente diverso da quello di PHP-FPM, il primo che scrive in un giorno crea il file con i propri
  permessi: tieni la cartella dei log scrivibile da entrambi (stesso utente, o gruppo comune con `chmod g+ws`), altrimenti
  l'altro non riesce a scrivere e le righe vanno perse in silenzio.
- Usando `FileLogger` direttamente: `new FileLogger($path, 'bot', 'info', retentionDays: 7)`; di default è 0 (nessuna rotazione).

## Errori di Telegram: 5xx, gruppi migrati, utenti che bloccano il bot

- **5xx**: `TelegramClient::call()` riprova (stesso budget `maxRetries` degli errori di rete, attesa 0,5 s × tentativo) anche
  le risposte 5xx, comprese quelle di un proxy con corpo HTML. Esaurito il budget restituisce la risposta fallita.
  Disattivabile con `TELEGRAM_RETRY_SERVER_ERRORS=false`. Attenzione: un 502/504 può nascondere un messaggio già
  consegnato, che in quel caso parte due volte.
  Lo stesso vale per `callMany()` e `broadcast()`: a ogni giro vengono rinviate **solo** le richieste fallite (mai quelle
  riuscite o con un errore definitivo 4xx), con lo stesso budget `maxRetries`: errori di rete (attesa 0,2 s × tentativo),
  5xx (0,5 s × tentativo, disattivabili come sopra) e 429 (si attende `retry_after`: per le richieste con una chat se ne
  occupa il rate limiter, per le altre il client). Una richiesta che continua a fallire dopo l'ultimo giro è restituita come
  risposta fallita, mai lanciata come eccezione. Anche qui un timeout può nascondere una richiesta già eseguita.
- **Gruppo diventato supergruppo**: Telegram risponde 400 con `parameters.migrate_to_chat_id`. Registra un ascoltatore e
  `call()` ripete la richiesta (una volta) sul nuovo id:

```php
$bot->client->onChatMigrated(function (int|string $old, int $new): void {
    // aggiorna il database: il vecchio id non vale più
});
```

  Senza ascoltatore la risposta fallita è restituita invariata (`$response->getMigrateToChatId()`). `callMany()` e
  `broadcast()` avvisano l'ascoltatore ma non rinviano il messaggio.
- **Destinatario irraggiungibile** (utente che ha bloccato il bot, utente disattivato, bot rimosso dal gruppo, chat
  inesistente): `onRecipientUnreachable()` viene chiamato da `call()`, `callMany()` e `broadcast()`, e sulla risposta
  esistono `isBotBlocked()`, `isChatUnavailable()` e `isRecipientUnreachable()`. Un ascoltatore che lancia
  un'eccezione viene loggato e ignorato.

```php
$bot->client->onRecipientUnreachable(function (int|string $chatId, TelegramResponse $r): void {
    // segna la chat come inattiva ed escludila dai prossimi invii
});
```
