[← README](../README.md) · 🇮🇹 Italiano · [🇬🇧 English](en/configuration.md)

# Configurazione

Tutta la configurazione arriva da un file `.env` (più eventuali variabili d'ambiente reali). Il modello completo è in `examples/.env.example`.

## Come viene letto il `.env`

`Bazzastyle\BazzaBot\Config\Env` è un parser `.env` minimale e senza dipendenze: supporta `CHIAVE=valore`, apici singoli/doppi, commenti `#` e righe vuote. **Non** c'è interpolazione di variabili, di proposito.

- I commenti inline ` #` vengono tolti solo dai valori **senza apici**.
- Se un valore contiene `#` (es. `COMMAND_PREFIXES=/,.,#`) scrivilo senza spazi prima del `#`, oppure tra doppi apici: `COMMAND_PREFIXES="/, ., #"`.
- Una variabile d'ambiente **reale** (`getenv`) ha la precedenza sul valore nel file: comodo per segreti iniettati da Docker/systemd.

```php
use Bazzastyle\BazzaBot\Config\Config;

$config = Config::fromEnvFile(__DIR__ . '/.env');

$config->getString('APP_LOG_PATH', 'var/bot.log');   // ?string
$config->getInt('RATE_LIMIT_GLOBAL_PER_SECOND', 30);  // ?int
$config->getBool('APP_DEBUG', false);                 // bool
$config->has('DB_DRIVER');                            // bool
$config->require('TELEGRAM_BOT_TOKEN');               // mixed, ConfigException se manca
```

## Riferimento delle variabili

### Telegram

| Variabile | Default | Descrizione |
|---|---|---|
| `TELEGRAM_BOT_TOKEN` | — | Token da @BotFather. **Obbligatorio**, salvo che il token sia passato a `Bot::fromEnvFile($path, $token)` (più bot, stesso codice). |
| `TELEGRAM_API_ENDPOINT` | `https://api.telegram.org/bot` | Base URL delle API (utile per un Bot API server locale). Deve terminare con `/bot`. |
| `TELEGRAM_UPDATE_MODE` | `polling` | Presente in `.env.example` come promemoria: il framework **non la legge**, è l'entrypoint (`webhook.php` o `poll.php`) a decidere la modalità. |
| `TELEGRAM_RETRY_SERVER_ERRORS` | `true` | Riprova le risposte 5xx. Metti `false` se non vuoi il rischio (raro) di doppio invio. |

### Webhook

| Variabile | Default | Descrizione |
|---|---|---|
| `TELEGRAM_WEBHOOK_SECRET` | — | Segreto confrontato con `hash_equals()` con l'header `X-Telegram-Bot-Api-Secret-Token`. Se vuoto, il webhook **non è autenticato** (viene scritto un warning nel log). Genera: `php -r "echo bin2hex(random_bytes(32));"` |
| `TELEGRAM_ALLOWED_IP_CHECK` | `false` | Verifica che l'IP sorgente sia negli intervalli Telegram (`149.154.160.0/20`, `91.108.4.0/22`). L'IP va passato esplicitamente a `handleWebhook(sourceIp: …)`. |
| `WEBHOOK_MAX_RETRIES` | `3` | Riconsegne massime di un update il cui handler fallisce. `0` = scarta al primo errore, `-1` = illimitate. |
| `WEBHOOK_DEDUP_TTL` | `21600` | Secondi per cui si ricorda un `update_id` gestito (6 ore). `0` disattiva la deduplicazione. |

### Routing e amministratori

| Variabile | Default | Descrizione |
|---|---|---|
| `COMMAND_PREFIXES` | `/` | Prefissi dei comandi separati da virgola, es. `/,.,#`. |
| `ADMINS` | vuoto | ID utente Telegram numerici separati da virgola; popolano `$bot->admins`. |

### Rate limit

| Variabile | Default | Descrizione |
|---|---|---|
| `RATE_LIMIT_GLOBAL_PER_SECOND` | `30` | Messaggi/secondo globali. |
| `RATE_LIMIT_CHAT_PER_SECOND` | `1` | Messaggi/secondo per singola chat. |
| `RATE_LIMIT_GROUP_PER_MINUTE` | `20` | Messaggi/minuto per gruppo. |
| `RATE_LIMIT_STORAGE` | `memory` | `memory` (polling) oppure `file` (webhook + PHP-FPM, stato condiviso tra processi). |
| `RATE_LIMIT_STORAGE_PATH` | `<cartella di APP_LOG_PATH>/rate_limit_<id>.json` | Solo con `file`. La cartella deve essere scrivibile. |

### Log

| Variabile | Default | Descrizione |
|---|---|---|
| `APP_DEBUG` | `false` | `true` abbassa il livello del log a `debug` (altrimenti `info`). |
| `APP_LOG_PATH` | `var/bot.log` | File di log. Con la rotazione attiva diventa `var/bot-AAAA-MM-GG.log`. |
| `LOG_RETENTION_DAYS` | `7` | Giorni di log conservati (oggi compreso). `0` = nessuna rotazione. |
| `APP_TIMEZONE` | `UTC` | Presente in `.env.example`, ma `Bot::fromEnvFile()` **non** chiama `date_default_timezone_set()`: imposta il fuso nel tuo `bootstrap.php` (`date_default_timezone_set($bot->config->getString('APP_TIMEZONE', 'UTC'));`) o in `php.ini`. Il cambio di giorno dei log segue il fuso di PHP. |
| `TELEGRAM_LOG_CHAT_ID` | vuoto | Chat che riceve i log di livello ≥ `TELEGRAM_LOG_LEVEL`. Vuoto = disabilitato. |
| `TELEGRAM_LOG_LEVEL` | `critical` | Livello PSR-3 minimo inviato su Telegram. |

### Database

| Variabile | Default | Descrizione |
|---|---|---|
| `DB_DRIVER` | vuoto | `mysql`, `pgsql` o `sqlite`. Vuoto = nessuna connessione (`$bot->database` è `null`). |
| `DB_HOST` / `DB_PORT` | `127.0.0.1` / `3306` (mysql), `5432` (pgsql) | Host e porta. **Con sqlite `DB_HOST` contiene il percorso del file** (o `:memory:`). |
| `DB_NAME` | — | Nome del database (mysql/pgsql). |
| `DB_USER` / `DB_PASSWORD` | — | Credenziali. |
| `DB_CHARSET` | `utf8mb4` | Charset della connessione. |

## Più bot, stesso `.env`

Lascia `TELEGRAM_BOT_TOKEN` vuoto nel `.env` condiviso e passa il token per richiesta: `Bot::fromEnvFile($path, $_GET['api'] ?? null)`. Vedi [Più bot, stesso codice](webhook.md#più-bot-stesso-codice-un-unico-webhookphp).

Gli stati su file (rate limit, contatori dei fallimenti, deduplicazione) usano un suffisso derivato da un **hash** del token: i bot che condividono il `.env` non si mescolano e il token non compare mai in un percorso.

## Cosa fa `Bot::fromEnvFile()`

1. Legge il `.env` (`Config`).
2. Costruisce il `FileLogger` (livello `debug` se `APP_DEBUG`, altrimenti `info`; rotazione giornaliera).
3. Sceglie il rate limiter (`memory` o `file`).
4. Se `TELEGRAM_LOG_CHAT_ID` è impostato, aggiunge un `TelegramLogHandler` con un client **dedicato** che logga solo su file (evita loop di notifiche in caso di blackout di Telegram) e li combina in un `MultiLogger`.
5. Costruisce il `TelegramClient`, il `Router` (con i prefissi), l'`AdminList` e il `WebhookValidator`.
6. Apre la connessione al database solo se `DB_DRIVER` è valorizzato.

Le proprietà pubbliche di `Bot` sono: `config`, `logger`, `client`, `router`, `database` (nullable), `admins`.
