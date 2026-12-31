[← README](../README.md) · 🇮🇹 Italiano · [🇬🇧 English](en/routing.md)

# Routing e handler

Il `Router` smista ogni `Update` verso **un solo** handler (la prima corrispondenza vince), dopo aver eseguito la pipeline di middleware. Gli handler sono callable che ricevono un `Context`.

## L'ordine di risoluzione

Per ogni update, dopo i middleware, il `Router` prova nell'ordine:

1. **Listener** del tipo di update (`listen()`): girano tutti, in ordine di registrazione; se uno chiama `$context->stopPropagation()` il resto (compreso il routing) viene saltato.
2. **Comandi** (`command()`), con i prefissi configurati.
3. **Callback esatte** (`callback()`), poi **callback a pattern** (`callbackPattern()`, `fnmatch`), solo per i `callback_query`.
4. **Handler per tipo di update** (`onUpdateType()`), qualunque tipo, anche `message`/`callback_query`.
5. **Testo** (`onText()`): messaggi con testo che nessuno ha gestito.
6. **Fallback** (`fallback()`): ultima spiaggia.

```php
use Bazzastyle\BazzaBot\Routing\Context;
use Bazzastyle\BazzaBot\Update\UpdateType;

$bot->router
    ->command('start', fn (Context $c) => $c->client->sendMessage(chat_id: $c->update->getChatId(), text: 'Benvenuto!'))
    ->callback('menu:main', $mainMenuHandler)
    ->callbackPattern('menu:*', $menuHandler)
    ->onUpdateType(UpdateType::Poll, $pollHandler)
    ->onText(fn (Context $c) => $c->client->sendMessage(chat_id: $c->update->getChatId(), text: 'Non ho capito.'))
    ->fallback(fn (Context $c) => $c->logger->debug('update non gestito'));
```

Tutti i metodi di registrazione restituiscono `static`, quindi sono concatenabili.

## Comandi e prefissi personalizzati

Di default il `Router` riconosce i comandi con `/` (la convenzione standard di Telegram), ma il prefisso è configurabile con `COMMAND_PREFIXES` nel `.env` (lista separata da virgole: `COMMAND_PREFIXES=/,.,#`). Con più prefissi, `/ban`, `.ban` e `#ban` attivano lo stesso handler: registralo una volta sola, **senza** il simbolo.

```php
$bot->router->command('ban', function (Context $context, string $args): void {
    // $args è il testo grezzo dopo il nome del comando, per intero:
    //   "/ban @mario spam nel gruppo"  -> $args = "@mario spam nel gruppo"
    //   ".ban @mario"                  -> $args = "@mario"
    //   "/ban" (senza argomenti)       -> $args = ""
    // Separare username e motivo spetta all'handler:
    [$target, $reason] = array_pad(explode(' ', $args, 2), 2, null);
});
```

Se assembli il `Router` a mano (senza `Bot::fromEnvFile()`), passa i prefissi al costruttore: `new Router(['/', '.', '#'])` (default `['/']`).

Il nome del comando è insensibile alle maiuscole e un eventuale `@nomebot` viene ignorato (`/start@MioBot` → `start`).

> **Nota:** se un prefisso è `#` e nel `.env` c'è uno spazio prima (`COMMAND_PREFIXES=/, ., #`) il parser interpreta `#` come inizio di commento e tronca il valore. Scrivi `COMMAND_PREFIXES=/,.,#` oppure `COMMAND_PREFIXES="/, ., #"`.

### Il comando visto da middleware e handler

`Update::getCommand()` conosce solo la convenzione Telegram (`/comando`). Ciò che il `Router` instrada davvero, con i prefissi di `COMMAND_PREFIXES`, lo espone il `Context`, già disponibile nei middleware (viene calcolato prima della pipeline):

```php
$context->command();           // "ban"  per "/ban x", ".ban x" e "#BAN x" (minuscolo, senza prefisso e senza @bot)
$context->commandArguments();  // "x"    ("" se non ci sono argomenti, null se non è un comando)
$context->commandPrefix();     // "/", "." o "#": quale prefisso l'ha introdotto
```

Un testo che non è un comando per il `Router` (ad esempio `/start` quando i prefissi sono solo `.`) dà `null`.

## Callback dei pulsanti inline

```php
use Bazzastyle\BazzaBot\Types\{InlineKeyboardButton, InlineKeyboardMarkup};

$bot->router->command('menu', function (Context $c): void {
    $markup = new InlineKeyboardMarkup(inline_keyboard: [
        [new InlineKeyboardButton(text: 'Opzione A', callback_data: 'menu:a')],
        [new InlineKeyboardButton(text: 'Opzione B', callback_data: 'menu:b')],
    ]);
    $c->client->sendMessage(chat_id: $c->update->getChatId(), text: "Scegli un'opzione:", reply_markup: $markup);
});

$bot->router->callbackPattern('menu:*', function (Context $c): void {
    $data = $c->update->getCallbackData();                 // "menu:a"
    $c->client->answerCallbackQuery(callback_query_id: $c->update->getCallbackQueryId(), text: "Hai scelto $data");
});
```

- `callback('esatto', $h)` confronta la stringa intera; ha la precedenza sui pattern.
- `callbackPattern('menu:*', $h)` usa `fnmatch()`; i pattern sono provati in ordine di registrazione.
- Ricorda di rispondere sempre con `answerCallbackQuery`, altrimenti il client mostra il caricamento.

## Comandi riservati agli amministratori

`ADMINS` nel `.env` è una lista di ID utente Telegram (numerici, separati da virgola) considerati amministratori del bot. `Bot::fromEnvFile()` la espone come `$bot->admins` (`Bazzastyle\BazzaBot\Auth\AdminList`):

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

`isAdmin()` accetta anche `null` (update senza `from`) e restituisce `false`. `AdminList` è indipendente da `Bot`: `new AdminList([111111111, 222222222])` oppure `AdminList::fromConfig($config)`.

> **Attenzione:** una closure PHP **non** cattura automaticamente le variabili esterne. Per usare `$bot->admins` (o `$bot->database`) in un handler serve `use ($bot)` esplicito. In alternativa usa `$context->client` e `$context->logger`, sempre disponibili sul `Context`.

## Middleware

Un middleware implementa `Bazzastyle\BazzaBot\Routing\MiddlewareInterface`. La pipeline è "a cipolla": ogni middleware decide se chiamare `$next($context)` (proseguire) oppure fermarsi.

```php
use Bazzastyle\BazzaBot\Routing\{Context, MiddlewareInterface};

final class LoadUser implements MiddlewareInterface
{
    public function __construct(private readonly \Bazzastyle\BazzaBot\Database\Connection $db) {}

    public function process(Context $context, \Closure $next): void
    {
        $rows = $this->db->query('SELECT * FROM users WHERE telegram_id = :id', [['id', $context->update->getFromId(), 'int']]);
        $context->set('user', $rows[0] ?? null);   // passa dati a valle

        $next($context);                           // prosegue; senza questa chiamata l'handler non gira
    }
}

$bot->router->middleware(new LoadUser($bot->database));
```

- `Context::set()/get()/has()` è il "sacchetto" di attributi per passare dati dai middleware agli handler.
- `Context::stopPropagation()` interrompe la pipeline: nessun altro middleware né handler verranno eseguiti.
- I middleware girano nell'ordine di registrazione.

## Un file per ogni tipo di update

Comandi e callback coprono i casi più comuni, ma un bot spesso deve reagire anche ad altri tipi (poll, `my_chat_member`, `chat_join_request`, `inline_query`…). `Router::onUpdateType()` registra un handler per un tipo specifico (enum `Bazzastyle\BazzaBot\Update\UpdateType`):

```php
use Bazzastyle\BazzaBot\Update\UpdateType;

$bot->router->onUpdateType(UpdateType::Poll, function (Context $context): void {
    $poll = $context->update->raw->poll;   // nessun accessor dedicato: stdClass grezzo di Telegram
    // ...
});
```

`onUpdateType()` mantiene **un solo** handler per tipo (l'ultimo registrato vince) e partecipa alla regola "la prima corrispondenza vince". Quando più moduli devono reagire allo stesso evento (statistiche, audit, moderazione…) usa `listen()`: tutti i listener del tipo girano, in ordine di registrazione, dopo i middleware e prima del routing, che sceglie comunque il suo unico handler.

```php
$bot->router->listen(UpdateType::Message, fn (Context $c) => $stats->count($c->update));
$bot->router->listen(UpdateType::Message, fn (Context $c) => $audit->log($c->update));
$bot->router->command('start', $startHandler);   // gira comunque, dopo i due listener
```

### I tipi di update (`UpdateType`)

| Caso | Valore | Caso | Valore |
|---|---|---|---|
| `Message` | `message` | `CallbackQuery` | `callback_query` |
| `EditedMessage` | `edited_message` | `ShippingQuery` | `shipping_query` |
| `GuestMessage` | `guest_message` | `PreCheckoutQuery` | `pre_checkout_query` |
| `ChannelPost` | `channel_post` | `PurchasedPaidMedia` | `purchased_paid_media` |
| `EditedChannelPost` | `edited_channel_post` | `Poll` | `poll` |
| `BusinessConnection` | `business_connection` | `PollAnswer` | `poll_answer` |
| `BusinessMessage` | `business_message` | `MyChatMember` | `my_chat_member` |
| `EditedBusinessMessage` | `edited_business_message` | `ChatMember` | `chat_member` |
| `DeletedBusinessMessages` | `deleted_business_messages` | `ChatJoinRequest` | `chat_join_request` |
| `MessageReaction` | `message_reaction` | `ChatBoost` | `chat_boost` |
| `MessageReactionCount` | `message_reaction_count` | `RemovedChatBoost` | `removed_chat_boost` |
| `InlineQuery` | `inline_query` | `ManagedBot` | `managed_bot` |
| `WidgetQuery` | `widget_query` | `Subscription` | `subscription` |
| `SharedWidgetQuery` | `shared_widget_query` | `Unknown` | tipo non riconosciuto |
| `ChosenInlineResult` | `chosen_inline_result` | | |

`UpdateType::detect(\stdClass $update)` determina il tipo di un update grezzo; i tipi che il framework non conosce danno `Unknown` invece di rompersi.

### I file di esempio in `examples/updates/`

| File | Tipi di update |
|---|---|
| `message.php` | `message` (solo se non è un comando riconosciuto) e i comandi `/start`, `/ping`, `/menu`, `/ban`, `/note` |
| `callback.php` | `callback_query` (solo se nessun `callback()`/`callbackPattern()` ha corrisposto) |
| `my_chat_member.php` | `my_chat_member` (il bot viene aggiunto/rimosso/promosso) |
| `chat_member.php` | `chat_member` (un altro utente entra/esce/cambia stato) |
| `request.php` | `chat_join_request` |
| `boost.php` | `chat_boost`, `removed_chat_boost` |
| `poll.php` | `poll`, `poll_answer` |
| `inline.php` | `inline_query`, `chosen_inline_result` |
| `shipping.php` / `checkout.php` / `purchased.php` | `shipping_query` / `pre_checkout_query` / `purchased_paid_media` |
| `reaction.php` | `message_reaction`, `message_reaction_count` |
| `channel.php` | `channel_post`, `edited_channel_post` |
| `business.php` | `business_connection`, `business_message`, `edited_business_message`, `deleted_business_messages` |
| `widget.php` | `widget_query`, `shared_widget_query` |
| `managed_bot.php` | `managed_bot` |
| `subscription.php` | `subscription` |

> **Nota:** `guest_message` non ha un file dedicato: ha la stessa forma di `message`, quindi `getText()`, `getChatId()`, `getCommand()`… funzionano allo stesso modo e i comandi già registrati continuano a funzionare. Rispondi con `answerGuestQuery()` invece di `sendMessage()`.

## L'oggetto `Update`

`Bazzastyle\BazzaBot\Update\Update` avvolge il `stdClass` di Telegram (disponibile in `->raw`) con accessor comodi:

| Metodo | Restituisce |
|---|---|
| `getChatId()` | `int\|string\|null` — la chat dell'update |
| `getFromId()` / `getFromUsername()` | `?int` / `?string` — il mittente |
| `getText()` | `?string` — testo o didascalia |
| `getMessageId()` | `?int` |
| `getCallbackData()` / `getCallbackQueryId()` | `?string` |
| `getMessage()` | `?Message` — anche il messaggio a cui è allegata una `callback_query` |
| `getFrom()` / `getChat()` | `?User` / `?Chat` (tipi oggetto) |
| `isCommand()` / `getCommand()` / `getCommandArgs()` | convenzione `/comando` di Telegram (`getCommandArgs()` è `null` se non ci sono argomenti) |
| `isGroupChat()` | `bool` |
| `->updateId` | `int` — l'`update_id` |
| `->type` | `UpdateType` |
| `->raw` | `\stdClass` originale |

`Update::fromJson()` e `Update::fromStdClass()` li costruiscono a mano (utile nei test).
