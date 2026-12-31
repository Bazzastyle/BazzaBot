[← README](../README.md) · 🇮🇹 Italiano · [🇬🇧 English](en/installation.md)

# Installazione e quick start

## Requisiti

| Requisito | Note |
|---|---|
| PHP ^8.2 | testato su 8.2, 8.3, 8.4 e 8.5 |
| `ext-curl`, `ext-json`, `ext-mbstring`, `ext-pdo` | obbligatorie |
| `ext-pdo_sqlite` / `ext-pdo_mysql` / `ext-pdo_pgsql` | solo per il driver di database che usi |
| `ext-pcntl` | consigliata: arresto pulito del polling (SIGINT/SIGTERM) |
| `psr/log` ^3.0 | installata da Composer |

## Installazione con Composer

```bash
composer require bazzastyle/bazzabot
```

Per sviluppare o estendere il framework in locale, usa un repository di tipo `path` (la cartella del framework accanto al tuo progetto):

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

> **Nota:** vincola la serie principale, ad esempio `"bazzastyle/bazzabot": "^4.0"` (accetta 4.x, mai 5). Per restare sulla serie 3 usa `^3.8`. La serie 2.x è un framework diverso (namespace `BazzaBot`). Vedi [Versioni e sicurezza](../VERSIONING.md).

## Primo bot

1. Crea il bot con [@BotFather](https://t.me/BotFather) e copia il token.
2. Crea la cartella del progetto e copia `examples/.env.example` in `.env`, impostando almeno `TELEGRAM_BOT_TOKEN`.
3. Scrivi un file PHP:

```php
<?php
require __DIR__ . '/vendor/autoload.php';

use Bazzastyle\BazzaBot\Bot;
use Bazzastyle\BazzaBot\Routing\Context;

$bot = Bot::fromEnvFile(__DIR__ . '/.env');

$bot->router->command('start', function (Context $context): void {
    $context->client->sendMessage(chat_id: $context->update->getChatId(), text: 'Ciao! Sono vivo.');
});

$bot->runPolling();   // oppure handleWebhook(...) — vedi "Webhook e polling"
```

4. Avvialo: `php poll.php`, poi scrivi `/start` al bot.

> **Importante:** chiama **sempre** i metodi generati con argomenti nominati (`chat_id: $id, text: 'ciao'`). Telegram può riordinare i parametri tra una versione e l'altra della Bot API; gli argomenti nominati non ne risentono. Vedi [API e tipi](api-and-types.md).

## Struttura consigliata

La cartella `examples/` del pacchetto è un bot completo che puoi copiare:

```
mybot/
├── .env                      # configurazione e segreti (mai nel webroot o nel VCS)
├── bootstrap.php             # costruisce $bot e carica gli handler
├── webhook.php               # entrypoint HTTP (webhook)
├── poll.php                  # entrypoint CLI (long polling)
├── setup.php                 # pagina web per impostare/rimuovere il webhook
├── updates/                  # un file per ogni tipo di update
│   ├── message.php           # comandi + fallback dei messaggi
│   ├── callback.php          # callback_data dei pulsanti inline
│   ├── my_chat_member.php
│   └── ...
└── var/                      # log, offset del polling, stato rate limit (scrivibile)
```

`bootstrap.php` carica automaticamente ogni file di `updates/` con `glob()`: per gestire un nuovo tipo di update basta aggiungere un file.

```php
<?php
// bootstrap.php
declare(strict_types=1);
require __DIR__ . '/vendor/autoload.php';

use Bazzastyle\BazzaBot\Bot;

// Più bot, stesso codice: ?api=<token> nell'URL del webhook ha la precedenza sul token del .env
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

echo "Avvio polling... CTRL+C per fermare\n";
$bot->runPolling(__DIR__ . '/var/polling.offset');
```

## Uso come libreria "pezzo per pezzo"

`Bot::fromEnvFile()` è comodo, ma non obbligatorio. Puoi assemblare solo ciò che ti serve:

```php
use Bazzastyle\BazzaBot\Http\TelegramClient;
use Bazzastyle\BazzaBot\RateLimit\TelegramRateLimiter;

$client = new TelegramClient(
    token: '123456:ABC...',
    rateLimiter: new TelegramRateLimiter(globalPerSecond: 30, chatPerSecond: 1, groupPerMinute: 20),
);

$client->sendMessage(chat_id: 123456789, text: 'Ciao dal client standalone');
```
