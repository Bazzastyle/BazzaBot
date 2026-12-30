[← README](../README.md) · 🇮🇹 Italiano · [🇬🇧 English](en/routing.md)

# Routing e handler

## Comandi e prefissi personalizzati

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

## Comandi riservati agli amministratori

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

### Il comando visto da middleware e handler

`Update::getCommand()` conosce solo la convenzione Telegram (`/comando`). Quello che il `Router` instrada davvero, con i
prefissi di `COMMAND_PREFIXES`, lo dà il `Context`, già disponibile ai middleware (si calcola prima della pipeline):

```php
$context->command();           // "ban"   per "/ban x", ".ban x" e "#BAN x" (minuscolo, senza prefisso e senza @bot)
$context->commandArguments();  // "x"     ("" se non ci sono argomenti, null se non è un comando)
$context->commandPrefix();     // "/", "." o "#": quale prefisso l'ha introdotto
```

Un testo che per il `Router` non è un comando (per esempio `/start` quando i prefissi sono solo `.`) dà `null`. Un
`Context` che non è passato da un `Router` ripiega su `Update::getCommand()`.

## Un file per ogni tipo di update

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
