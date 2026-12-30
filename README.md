# bazzastyle/bazzabot

[![Tests](https://github.com/Bazzastyle/BazzaBot/actions/workflows/tests.yml/badge.svg?branch=master)](https://github.com/Bazzastyle/BazzaBot/actions/workflows/tests.yml)
[![Ultima versione](https://img.shields.io/packagist/v/bazzastyle/bazzabot)](https://packagist.org/packages/bazzastyle/bazzabot)
[![Scaricamenti](https://img.shields.io/packagist/dt/bazzastyle/bazzabot)](https://packagist.org/packages/bazzastyle/bazzabot/stats)
[![PHP](https://img.shields.io/packagist/dependency-v/bazzastyle/bazzabot/php)](composer.json)
[![Copertura](https://codecov.io/gh/Bazzastyle/BazzaBot/graph/badge.svg)](https://codecov.io/gh/Bazzastyle/BazzaBot)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%208-brightgreen)](phpstan.neon)
[![Licenza](https://img.shields.io/github/license/Bazzastyle/BazzaBot)](LICENSE)
[![Rigenerazione API](https://github.com/Bazzastyle/BazzaBot/actions/workflows/regenerate-api.yml/badge.svg)](https://github.com/Bazzastyle/BazzaBot/actions/workflows/regenerate-api.yml)
[![Ultimo commit](https://img.shields.io/github/last-commit/Bazzastyle/BazzaBot)](https://github.com/Bazzastyle/BazzaBot/commits/master)
[![Issue aperte](https://img.shields.io/github/issues/Bazzastyle/BazzaBot)](https://github.com/Bazzastyle/BazzaBot/issues)
[![Stelle](https://img.shields.io/github/stars/Bazzastyle/BazzaBot?style=flat)](https://github.com/Bazzastyle/BazzaBot/stargazers)

🇮🇹 Italiano · [🇬🇧 English](README.en.md)

Framework PHP OOP puro per costruire bot Telegram con le [Bot API](https://core.telegram.org/bots/api).
Nessuna dipendenza runtime a parte le estensioni PHP native (`curl`, `json`, `mbstring`, `PDO`) e
`psr/log` (sole interfacce). Concorrenza tramite `curl_multi` nativo, nessun event loop esterno.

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
  (vedi "Rate limit condiviso tra processi").
- **Risposte tipizzate**: `->value()` su ogni metodo generato (`sendMessage()` dà un `Message`, `getChatAdministrators()` una lista di `ChatMemberOwner`/`ChatMemberAdministrator`/...), `resultAs()` e gli accessori `Update::getMessage()`,
  `getFrom()`, `getChat()` restituiscono oggetti `Types\*` invece di `stdClass` (vedi "Risposte tipizzate").
- **Update falliti nel webhook**: Telegram riconsegna un update che risponde con errore; il numero di
  riconsegne è limitato (vedi "Update che falliscono nel webhook").
- **Compatibilità garantita dai test**: uno snapshot delle firme dei metodi generati segnala ogni cambiamento che
  romperebbe i chiamanti, a ogni rigenerazione e in CI (vedi "Aggiornare metodi e types").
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

Oppure, per svilupparlo/estenderlo localmente, come repository path (come già fatto per gli
altri pacchetti `bazzastyle/*` in questo progetto):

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

### Comandi e prefissi personalizzati

Di default il `Router` riconosce i comandi con `/` (la convenzione Telegram standard), ma il
prefisso è configurabile tramite `COMMAND_PREFIXES` nel `.env` (lista separata da virgola: es.
`COMMAND_PREFIXES=/,.,#`). Con più prefissi configurati, `/ban`, `.ban` e `#ban` attivano tutti
lo stesso handler — registralo una sola volta, senza il simbolo:

```php
$bot->router->command('ban', function (Context $context, string $args): void {
    // $args è il testo grezzo dopo il nome del comando, per intero:
    //   "/ban @mario spam nel gruppo"  -> $args = "@mario spam nel gruppo"
    //   ".ban @mario"                  -> $args = "@mario"
    //   "#ban testo libero"            -> $args = "testo libero"
    //   "/ban" (senza argomenti)       -> $args = ""
    // Separare un username da un motivo (o qualsiasi altro token) tocca all'handler:
    [$target, $reason] = array_pad(explode(' ', $args, 2), 2, null);
});
```

Se assembli il `Router` a mano invece di usare `Bot::fromEnvFile()`, passa i prefissi al
costruttore: `new Router(['/', '.', '#'])` (default `['/']` se omesso).

> Nota sul file `.env`: se un prefisso è `#` e nel valore ci sono spazi prima di esso (es.
> `COMMAND_PREFIXES=/, ., #`), il parser lo interpreta come inizio di un commento e tronca il
> valore. Scrivi il valore senza spazi (`COMMAND_PREFIXES=/,.,#`) oppure racchiudilo tra doppi
> apici (`COMMAND_PREFIXES="/, ., #"`).

### Comandi riservati agli amministratori

`ADMINS` nel `.env` è una lista di ID utente Telegram (numerici, separati da virgola) considerati
amministratori del bot: `Bot::fromEnvFile()` la espone come `$bot->admins`
(`Bazzastyle\BazzaBot\Auth\AdminList`), pronta per un controllo in qualunque handler:

```
ADMINS=111111111,222222222
```

```php
$bot->router->command('ban', function (Context $context, string $args) use ($bot): void {
    if (!$bot->admins->isAdmin($context->update->getFromId())) {
        $context->client->sendMessage(chat_id: $context->update->getChatId(), text: 'Comando riservato agli amministratori.');

        return;
    }

    // ...
});
```

`isAdmin()` accetta anche `null` (es. per tipi di update senza un `from`, dove
`getFromId()` restituisce `null`) e ritorna semplicemente `false`, senza bisogno di un
controllo separato. `AdminList` è indipendente da `Bot`: puoi costruirla a mano
(`new AdminList([111111111, 222222222])`) o da una `Config` qualsiasi
(`AdminList::fromConfig($config)`), anche fuori da `Bot::fromEnvFile()`.

> `$bot` non viene catturato automaticamente in una closure (vedi il gotcha descritto più sotto):
> serve `use ($bot)` esplicito per usare `$bot->admins` dentro un handler, come nell'esempio sopra
> e in `examples/updates/message.php` (comando `/ban`).

#### Il comando visto da middleware e handler

`Update::getCommand()` conosce solo la convenzione Telegram (`/comando`). Quello che il `Router` instrada davvero, con i
prefissi di `COMMAND_PREFIXES`, lo dà il `Context`, già disponibile ai middleware (si calcola prima della pipeline):

```php
$context->command();           // "ban"   per "/ban x", ".ban x" e "#BAN x" (minuscolo, senza prefisso e senza @bot)
$context->commandArguments();  // "x"     ("" se non ci sono argomenti, null se non è un comando)
$context->commandPrefix();     // "/", "." o "#": quale prefisso l'ha introdotto
```

Un testo che per il `Router` non è un comando (per esempio `/start` quando i prefissi sono solo `.`) dà `null`. Un
`Context` che non è passato da un `Router` ripiega su `Update::getCommand()`.

### Un file per ogni tipo di update

Comandi e callback_data coprono i casi più comuni, ma un bot spesso deve reagire anche ad altri
tipi di update (poll, my_chat_member, chat_join_request, inline_query, ...). `Router::onUpdateType()`
registra un handler per uno specifico tipo (enum `Bazzastyle\BazzaBot\Update\UpdateType`):

```php
use Bazzastyle\BazzaBot\Update\UpdateType;

$bot->router->onUpdateType(UpdateType::Poll, function (Context $context): void {
    $poll = $context->update->raw->poll; // niente accessori dedicati: stdClass grezzo di Telegram
    // ...
});
```

`onUpdateType()` tiene **un solo** handler per tipo (l'ultimo registrato vince) e partecipa al "vince il primo che
corrisponde". Quando più moduli devono reagire allo stesso evento (statistiche, audit, moderazione...) usa `listen()`:
tutti gli ascoltatori del tipo girano, in ordine di registrazione, dopo i middleware e prima del routing, che poi sceglie
comunque il suo unico handler.

```php
$bot->router->listen(UpdateType::Message, fn (Context $c) => $stats->count($c->update));
$bot->router->listen(UpdateType::Message, fn (Context $c) => $audit->log($c->update));
$bot->router->command('start', $startHandler);   // gira comunque, dopo i due ascoltatori
```

Un ascoltatore che chiama `$context->stopPropagation()` interrompe gli ascoltatori successivi e il routing.

`examples/updates/` contiene un file per ciascun tipo non gestito da comando/callback (uno per
file come in `vendor/bazzastyle/bazzabot/example/update/`, ma qui ogni file si registra da solo
su `$bot->router` invece di essere incluso condizionalmente da un dispatcher centrale):

| File | Tipi di update |
|---|---|
| `message.php` | `message` (solo se non è un comando riconosciuto — vedi nota sotto) |
| `callback.php` | `callback_query` (solo se `callback_data` non ha trovato una `callback()`/`callbackPattern()` registrata — vedi nota sotto) |
| `my_chat_member.php` | `my_chat_member` (il bot viene aggiunto/rimosso/promosso) |
| `chat_member.php` | `chat_member` (un altro utente entra/esce/cambia stato) |
| `request.php` | `chat_join_request` |
| `boost.php` | `chat_boost`, `removed_chat_boost` |
| `poll.php` | `poll`, `poll_answer` |
| `inline.php` | `inline_query`, `chosen_inline_result` |
| `shipping.php` | `shipping_query` |
| `checkout.php` | `pre_checkout_query` |
| `purchased.php` | `purchased_paid_media` |
| `reaction.php` | `message_reaction`, `message_reaction_count` |
| `channel.php` | `channel_post`, `edited_channel_post` |
| `business.php` | `business_connection`, `business_message`, `edited_business_message`, `deleted_business_messages` |
| `widget.php` | `widget_query`, `shared_widget_query` |
| `managed_bot.php` | `managed_bot` |
| `subscription.php` | `subscription` |

`examples/bootstrap.php` li carica tutti automaticamente (`glob(__DIR__ . '/updates/*.php')`):
per gestire un nuovo tipo aggiungi semplicemente un file lì, senza toccare `bootstrap.php`.

`message.php` e `callback.php` sono gli unici due che si affiancano a un meccanismo più
specifico già esistente, invece di essere l'unico gestore del tipo, e sono anche il posto dove
vivono le registrazioni stesse:

- **`examples/updates/message.php`**: qui ci sono sia i comandi (`/start`, `/ping`, `/menu`,
  `/ban`, registrati con `command()`) sia il fallback per i messaggi che non sono un comando
  riconosciuto (`onUpdateType(UpdateType::Message, ...)`).
- **`examples/updates/callback.php`**: qui c'è sia il callback specifico del menu
  (`callbackPattern('menu:*', ...)`) sia il fallback per `callback_data` non riconosciuti
  (`onUpdateType(UpdateType::CallbackQuery, ...)`).

Il `Router` prova sempre prima `command()` (per i messaggi) e `callback()`/`callbackPattern()`
(per i callback_query), e solo se **nessuno** di questi matcha arriva al rispettivo
`onUpdateType()` nello stesso file — esattamente come nel dispatcher a `isset()` di riferimento,
dove `update/callback.php` viene incluso solo quando l'update è un `callback_query` (qui, in
più, solo se non già gestito da una `callback()`/`callbackPattern()` più specifica registrata
prima nello stesso file). Per aggiungere un nuovo comando o un nuovo callback, modifica
direttamente `message.php`/`callback.php` (o aggiungi un altro `command()`/`callbackPattern()`
in un file a parte: vengono comunque caricati tutti da `bootstrap.php`). Ordine di prova
completo: comandi → callback esatti/pattern → `onUpdateType()` (qualunque tipo, incluso
`message`/`callback_query`) → `onText()` → `fallback()`.

> Attenzione se scrivi closure che usano `$bot` (es. `$bot->logger`) dentro un file caricato da
> `bootstrap.php`: PHP non cattura automaticamente le variabili esterne in una closure. Usa
> `$context->logger`/`$context->client` (sempre disponibili sull'oggetto `Context` passato come
> parametro) invece di `$bot->...`, oppure dichiara esplicitamente `use ($bot)`.

> `guest_message` (tipo `UpdateType::GuestMessage`) non ha un file dedicato: ha la stessa forma
> di `message` (stesso oggetto `Message`), quindi `Update` lo tratta allo stesso modo —
> `getText()`/`getChatId()`/`getCommand()`/ecc. funzionano identici, e i comandi già registrati
> con `command()` continuano a funzionare. Rispondi con `answerGuestQuery()` invece di
> `sendMessage()` (vedi la [documentazione ufficiale](https://core.telegram.org/bots/api#update)).

### Pagina web di setup del webhook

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
"Più bot, stesso codice"), usa questa pagina una volta per ciascun token, impostando come URL
`.../webhook.php?api=<token del bot>` — la pagina in sé resta a singolo bot, cambia solo l'URL
che scrivi nel campo "URL".

> Sicurezza: chiunque acceda a questa pagina può cambiare il webhook del bot configurato in
> `examples/.env`. Non esporla pubblicamente senza protezione — imposta la variabile d'ambiente
> `SETUP_ACCESS_TOKEN` per richiedere `?access_token=...` a ogni richiesta, oppure limita
> l'accesso via webserver/IP, oppure cancella il file dopo l'uso.

### Più bot, stesso codice (un solo webhook.php condiviso)

Il framework supporta il caso di **un solo `webhook.php` deployato una volta sola**, che serve N
bot distinti, distinguendoli in base al token passato nell'URL del webhook — lo stesso approccio
già usato in questo progetto da altri bot (es. `ProjectOneXBot/index.php`, che legge `$_GET['api']`).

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

### Coprire l'intera API Telegram

Ogni metodo delle Bot API è disponibile come metodo PHP tipizzato, con i parametri obbligatori
come argomenti posizionali e quelli opzionali come argomenti nominati (named arguments):

```php
$bot->client->sendMessage(chat_id: $chatId, text: 'Ciao', parse_mode: 'HTML');

$bot->client->promoteChatMember(
    chat_id: $chatId,
    user_id: $userId,
    can_delete_messages: true,
);
```

Per un metodo aggiunto da Telegram dopo l'ultima rigenerazione (quindi non ancora presente in
`src/Http/GeneratedMethods.php`), usa `call()` con un array esplicito:

```php
$bot->client->call('someBrandNewMethod', ['chat_id' => $chatId]);
```

Funziona anche il `__call()` magico, con argomenti con nome come sui metodi generati (o con un solo array):

```php
$bot->client->someBrandNewMethod(chat_id: $chatId, flag: true);
$bot->client->someBrandNewMethod(['chat_id' => $chatId]);
```

Gli argomenti posizionali (o misti a quelli con nome) sono rifiutati con `BadMethodCallException`: senza una firma
generata non c'è un nome da dare al parametro.

### Usare i Types come oggetti invece di array

Ogni oggetto delle Bot API (`InlineKeyboardMarkup`, `InlineKeyboardButton`, `ReplyParameters`,
`ChatPermissions`, `InputMediaPhoto`, ...) è una classe in `Bazzastyle\BazzaBot\Types\`: readonly,
con i campi obbligatori come parametri posizionali e quelli opzionali come argomenti nominati,
e implementa `\JsonSerializable`. I metodi tipizzati generati li accettano direttamente al posto
dell'array grezzo:

```php
use Bazzastyle\BazzaBot\Types\InlineKeyboardButton;
use Bazzastyle\BazzaBot\Types\InlineKeyboardMarkup;

$markup = new InlineKeyboardMarkup(inline_keyboard: [
    [
        new InlineKeyboardButton(text: 'Menu', callback_data: 'menu:main'),
        new InlineKeyboardButton(text: 'Sito', url: 'https://example.com'),
    ],
]);

$bot->client->sendMessage(chat_id: $chatId, text: 'Scegli:', reply_markup: $markup);
```

Un array associativo grezzo resta comunque sempre accettato come alternativa (utile per campi
non ancora modellati o per chi preferisce costruirlo a mano): ogni parametro tipizzato contro un
Type accetta anche `array`. Gli oggetti annidati (es. i bottoni dentro la tastiera) vengono
serializzati ricorsivamente in automatico da `json_encode()`.

I tipi "astratti" della spec Telegram (es. `InputMedia`, `ChatMember`, `BotCommandScope`, che
nella documentazione ufficiale sono "deve essere uno tra...") diventano interfacce PHP marker
(`interface InputMedia extends \JsonSerializable {}`), implementate dalle rispettive classi
concrete (`InputMediaPhoto`, `InputMediaVideo`, ...), così un parametro tipizzato `InputMedia|array`
accetta qualunque variante concreta.

`Bazzastyle\BazzaBot\Http\InputFile` (upload di file locali) resta una classe a parte, non
generata: rappresenta un concetto diverso (un file sul filesystem locale), non un oggetto
dati della Bot API.

#### Aggiornare metodi e types quando esce una nuova versione delle Bot API

`src/Http/GeneratedMethods.php` e ogni classe/interfaccia in `src/Types/` sono generati
automaticamente da `tools/generate-methods.php` e `tools/generate-types.php` a partire dalla spec
machine-readable mantenuta dalla community su
[davtur19/TuriBotGen](https://github.com/davtur19/TuriBotGen) (la stessa fonte usata da
`bazzastyle/bazzabot`), tenuta allineata a ogni release ufficiale delle Bot API. Per rigenerare
tutto dopo un aggiornamento Telegram:

```bash
php tools/generate-api.php   # equivale a: generate-types.php + generate-methods.php + generate-registry.php
composer dump-autoload       # solo se sono stati aggiunti nuovi Types (nuove classi)
composer test
```

Dopo la rigenerazione `generate-api.php` esegue da solo `tools/check-signatures.php` (vedi sotto) e termina con
codice di uscita 1 se trova cambiamenti che romperebbero i chiamanti. `composer regenerate` fa tutto in sequenza:
rigenera, controlla le firme ed esegue i test.

I comandi riscrivono interamente i file generati (in `src/Types/` vengono cancellati solo i file
che hanno l'header "AUTO-GENERATED", per non toccare eventuali file aggiunti a mano per errore):
rivedi il diff (`git diff` se il pacchetto è versionato) prima di committare. Non modificare mai
a mano i file generati — le modifiche andrebbero perse alla rigenerazione successiva.

### Risposte tipizzate

I Types descrivono ciò che invii, ma anche ciò che ricevi. Ogni metodo generato sa che cosa restituisce Telegram, e
`value()` te lo dà già tipizzato:

```php
$message = $bot->client->sendMessage(chat_id: $chatId, text: 'Ciao')->value();   // Message
$message->message_id;                    // int
$message->chat->type;                    // Chat, non stdClass
$message->entities;                      // list<MessageEntity>

$admins = $bot->client->getChatAdministrators(chat_id: $groupId)->value();       // list<ChatMember>
foreach ($admins as $admin) {
    if ($admin instanceof ChatMemberOwner) { /* ... */ }                          // creator
    if ($admin instanceof ChatMemberAdministrator) { $admin->can_delete_messages; }
}

$bot->client->deleteMessage(chat_id: $chatId, message_id: 5)->value();           // bool
$bot->client->getChatMemberCount(chat_id: $groupId)->value();                    // int

// Dentro un handler:
$context->update->getMessage(); // ?Message (anche il messaggio a cui è legato un callback_query)
$context->update->getFrom();    // ?User
$context->update->getChat();    // ?Chat
```

- Il tipo è anche nel docblock (`@return TelegramResponse<Message>`, `TelegramResponse<list<ChatMember>>`), quindi
  PHPStan e l'IDE lo conoscono; la firma nativa resta `TelegramResponse`, per questo non cambia nulla per il codice
  esistente. Un metodo che può rispondere in due modi (`editMessageText`: `Message` o `true`) dà quello arrivato.
- `value()` lancia `TelegramApiException` se la risposta non è `ok` (come `throwIfError()`) e `HydrationException` se il
  risultato non ha la forma documentata. Il risultato grezzo resta in `$response->result`. Per un metodo che il
  framework non conosce (una `call()` per un metodo Bot API più nuovo) `value()` restituisce il risultato decodificato.
- `resultAs($class)` e `resultListAs($class)` restano per chi vuole scegliere la classe.
- L'idratazione è ricorsiva: oggetti annidati (`$message->chat`), **liste** anche di liste (`$message->entities`,
  `$markup->inline_keyboard[0][0]`) e **tipi astratti** (`MessageOrigin`, `ChatMember`, `ReactionType`,
  `TransactionPartner`, ...), la cui classe concreta si sceglie dal campo discriminante (`type`, `status` o `source`).
  Serializzando il risultato con `json_encode()` si riottiene lo stesso payload.
- Restano array associativi: un valore astratto con discriminante assente o **sconosciuto** (una variante aggiunta da
  una Bot API più nuova: il tuo codice non si rompe), e i tre tipi astratti senza discriminante (`MaybeInaccessibleMessage`,
  `InlineQueryResult`, `InputMessageContent`). I campi che la tua versione dei Types non conosce vengono ignorati.
- Le tabelle usate (cosa restituisce ogni metodo, quali campi sono liste, quale discriminante) sono in
  `src/Http/TypeRegistry.php`, generato da `tools/generate-registry.php`; un test controlla che sia coerente con
  Types e metodi, così una rigenerazione parziale non passa inosservata.

### Update che falliscono nel webhook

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

### Rate limit condiviso tra processi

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

### Broadcast concorrente

```php
foreach ($bot->client->broadcast('sendMessage', $chatIds, ['text' => 'Novità!']) as $chatId => $response) {
    if (!$response->ok) {
        $bot->logger->warning('Invio fallito', ['chat_id' => $chatId, 'description' => $response->description]);
    }
}
```

Il rate limiter è applicato automaticamente sia alle chiamate singole che a quelle concorrenti.

### Database

```php
if ($bot->database !== null) {
    $bot->database->execute(
        'INSERT INTO users (telegram_id, name) VALUES (:id, :name)',
        [['id', $context->update->getFromId(), 'int'], ['name', 'Mario', 'str']],
    );
}
```

Se `DB_DRIVER` richiede un'estensione PDO non installata, viene lanciata una `ConfigException`
con il nome esatto dell'estensione da abilitare (es. `ext-pdo_sqlite`), invece di un errore PDO
criptico.

Esempio completo — creazione tabella se non esiste, insert e select — nel comando `/note` di
`examples/updates/message.php`: usa `$db->pdo()->getAttribute(PDO::ATTR_DRIVER_NAME)` per
scegliere a runtime la sintassi della chiave auto-incrementante corretta (sqlite/pgsql/mysql
differiscono), poi `execute()` per `CREATE TABLE IF NOT EXISTS`/`INSERT` e `query()` per il
`SELECT`, sempre con parametri legati come tuple `[nome, valore, tipo]` (mai concatenazione di
stringhe nell'SQL).

### Compatibilità delle firme

La spec Telegram può cambiare tra una versione e l'altra l'ordine dei campi o quali sono obbligatori (la Bot API 10.5.0
ha reso `chat_id` opzionale: `sendMessage($chatId, 'testo')` posizionale avrebbe passato `$chatId` come testo).
`tests/Fixtures/method-signatures.json` registra la firma di tutti i metodi generati, e
`tools/check-signatures.php` (e `SignatureCompatibilityTest`, in CI) li confronta con quella attuale. Segnala come
**rotture**: metodo rimosso, parametro rimosso o spostato, parametro che diventa obbligatorio o che accetta meno tipi,
nuovo parametro obbligatorio, tipo di ritorno cambiato. Sono invece compatibili: nuovi metodi, nuovi parametri
opzionali **in fondo**, un parametro che da obbligatorio diventa opzionale, un tipo che si allarga.

Per i parametri conviene comunque usare sempre gli argomenti nominati (`chat_id: $id`), che non dipendono dall'ordine.

Se una rottura è voluta, va rilasciata come versione major; dopo averla rivista si registra la nuova baseline con
`php tools/snapshot-signatures.php` (o `composer snapshot-signatures`) e la si committa insieme alla rigenerazione.

### Integrazione continua

- `.github/workflows/tests.yml`: a ogni push e pull request esegue controllo firme e test su PHP 8.2–8.5, con
  `pdo_sqlite` attivo (i test del database non vengono saltati) e fallendo su deprecazioni e warning.
- `.github/workflows/regenerate-api.yml`: ogni lunedì (e a richiesta) rigenera metodi e Types dalla spec, controlla le
  firme, esegue i test e apre una pull request. Se ci sono rotture o test falliti la PR è una **bozza** con il problema
  scritto nella descrizione, così non si unisce per distrazione. Le PR aperte con `GITHUB_TOKEN` non avviano gli altri
  workflow: imposta il secret `REGEN_TOKEN` (un personal access token) per far girare `Tests` anche sulla PR.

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

## Testare i propri handler senza rete

`Bazzastyle\BazzaBot\Testing\FakeTelegram` è un `TelegramClient` vero collegato a un trasporto finto: gli handler girano
invariati, ma nulla esce dal processo. Serve PHPUnit solo se lo usi nei tuoi test (le asserzioni sono quelle di PHPUnit;
senza PHPUnit lanciano `AssertionError`).

```php
use Bazzastyle\BazzaBot\Testing\FakeTelegram;

$telegram = FakeTelegram::create();
$telegram->reply('sendMessage', ['message_id' => 5, 'date' => 1, 'chat' => ['id' => 7, 'type' => 'private']]);

$router = (new Router())->command('start', function (Context $c): void {
    $c->client->sendMessage(chat_id: $c->update->getChatId(), text: 'Benvenuto');
});

$telegram->dispatch($router, [
    'update_id' => 1,
    'message' => ['message_id' => 1, 'date' => 1, 'chat' => ['id' => 7, 'type' => 'private'], 'text' => '/start'],
]);

$telegram->assertSent('sendMessage', ['chat_id' => 7, 'text' => 'Benvenuto'], times: 1);
```

- `reply($method, $result)` e `fail($method, $codice, $descrizione, $parametri)` accodano le risposte (utente che ha
  bloccato il bot, 429, `migrate_to_chat_id`...); `failNetwork($method)` simula un errore di rete. Senza risposte in coda
  ogni chiamata riesce con `true`.
- `assertSent()` confronta solo i parametri elencati, dopo un round trip JSON: un oggetto `Types\*` e il suo array
  equivalente sono la stessa cosa. `requests()` restituisce tutte le chiamate registrate.
- I retry sono disattivati di default (`create(maxRetries: 1)` per provarli), così i test non dormono.
- Per costruire un client con impostazioni proprie, passa un `Testing\FakeTransport` (implementa `HttpTransport`) come
  ultimo parametro di `TelegramClient`.

## Errori di Telegram: 5xx, gruppi migrati, utenti che bloccano il bot

- **5xx**: `TelegramClient::call()` riprova (stesso budget `maxRetries` degli errori di rete, attesa 0,5 s × tentativo) anche
  le risposte 5xx, comprese quelle di un proxy con corpo HTML. Esaurito il budget restituisce la risposta fallita.
  Disattivabile con `TELEGRAM_RETRY_SERVER_ERRORS=false`. Attenzione: un 502/504 può nascondere un messaggio già
  consegnato, che in quel caso parte due volte.
  Lo stesso vale per `callMany()` e `broadcast()`: a ogni giro vengono rinviate **solo** le richieste che hanno avuto un
  5xx (mai quelle riuscite o fallite con un 4xx), con lo stesso budget e la stessa attesa. Errori di rete e 429 in bulk
  non vengono rinviati: la risposta fallita è restituita per quella richiesta.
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

## Test

```bash
composer install
composer test
```

I test che richiedono un driver PDO non disponibile vengono saltati automaticamente
(`markTestSkipped`); il test "driver non disponibile" viene invece saltato quando il driver è
presente (verifica il path opposto).

### Qualità: analisi statica e copertura

```bash
composer analyse          # PHPStan livello 8 su src/ (esclusi i file generati)
composer test:coverage    # phpunit + build/clover.xml (serve xdebug in modalità coverage oppure pcov)
composer check-coverage   # fallisce se la copertura delle righe è sotto la soglia
```

- Con xdebug: `XDEBUG_MODE=coverage composer test:coverage`. phpdbg **non** è più supportato da PHPUnit.
- Copertura attuale ≈ 95% delle righe di `src/` (esclusi `src/Types` e `GeneratedMethods.php`); la soglia in CI
  (`COVERAGE_MIN` in `.github/workflows/tests.yml`) è 90 e va alzata man mano.
- `TelegramClient`, `CurlMultiPool` e `PollingRunner` sono testati contro un **server Telegram finto**
  (`tests/Support/FakeTelegramServer.php`, un processo PHP locale a eventi): nessun test tocca la rete reale.
  Simula errori API, 429 con `retry_after`, risposte malformate, timeout e ritardi, e permette di misurare la
  concorrenza di `callMany()`/`broadcast()`.
- `NamedArgumentsHygieneTest` fallisce se in `src/`, `examples/`, `tools/` o negli esempi del README compare una
  chiamata posizionale a un metodo generato (la firma segue lo schema Telegram e può cambiare ordine).

## Note di design

- Nessun `exit()`/chiamata di rete dentro il layer database: gli errori risalgono sempre come
  `DatabaseException`.
- Il rate limiter di default (`RATE_LIMIT_STORAGE=memory`) tiene i bucket in memoria del processo: è corretto per il
  polling ma non per webhook + PHP-FPM, dove serve `RATE_LIMIT_STORAGE=file` (vedi "Rate limit condiviso tra processi").
- L'allowlist IP del webhook è opzionale e disattivata di default: l'IP sorgente va passato
  esplicitamente da chi integra il framework, mai letto automaticamente da header spoofabili.
- Il logger verso Telegram (`TelegramLogHandler`) usa un client dedicato collegato solo al logger
  su file, per evitare che un'interruzione prolungata di Telegram inneschi un loop di notifiche
  fallite che si rilogano a vicenda.