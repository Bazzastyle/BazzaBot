[← README](../README.md) · 🇮🇹 Italiano · [🇬🇧 English](en/api-and-types.md)

# API Telegram e tipi

## Copertura dell'intera API

Ogni metodo della Bot API è disponibile come metodo PHP tipizzato di `TelegramClient`, da chiamare **sempre con argomenti nominati**: la firma segue la specifica Telegram, che può riordinare i parametri tra le versioni (vedi [Versioni](../VERSIONING.md)).

```php
$bot->client->sendMessage(chat_id: $chatId, text: 'Ciao', parse_mode: 'HTML');

$bot->client->promoteChatMember(
    chat_id: $chatId,
    user_id: $userId,
    can_delete_messages: true,
);
```

Per un metodo aggiunto da Telegram dopo l'ultima rigenerazione (quindi non ancora in `src/Http/GeneratedMethods.php`) usa `call()` con un array esplicito:

```php
$bot->client->call('someBrandNewMethod', ['chat_id' => $chatId]);
```

Funziona anche il `__call()` magico, con argomenti nominati come sui metodi generati (oppure con un solo array):

```php
$bot->client->someBrandNewMethod(chat_id: $chatId, flag: true);
$bot->client->someBrandNewMethod(['chat_id' => $chatId]);
```

Gli argomenti posizionali (o misti ai nominati) sono rifiutati con `BadMethodCallException`: senza una firma generata non c'è un nome da dare al parametro.

## `TelegramResponse`

Ogni chiamata restituisce un `TelegramResponse` (anche in caso di errore API: **non** lancia eccezioni da sola).

| Membro | Descrizione |
|---|---|
| `->ok` | `bool` — esito dichiarato da Telegram |
| `->result` | risultato grezzo decodificato |
| `->description`, `->errorCode` | dettagli dell'errore (`?string`, `?int`) |
| `->parameters` | `?array` — parametri della risposta (`retry_after`, `migrate_to_chat_id`) |
| `->method` | `?string` — metodo che ha prodotto la risposta |
| `value()` | risultato **tipizzato** (vedi sotto); lancia `TelegramApiException` se `!ok` |
| `resultAs($class)` / `resultListAs($class)` | idrata in una classe a scelta |
| `throwIfError()` | lancia `TelegramApiException` se `!ok`, altrimenti restituisce la risposta |
| `getRetryAfter()` / `isRateLimited()` | gestione 429 |
| `isServerError()` | risposta 5xx |
| `getMigrateToChatId()` | id del nuovo supergruppo dopo una migrazione |
| `isBotBlocked()` / `isChatUnavailable()` / `isRecipientUnreachable()` | destinatario irraggiungibile |

## Usare i Tipi come oggetti invece degli array

Ogni oggetto della Bot API (`InlineKeyboardMarkup`, `InlineKeyboardButton`, `ReplyParameters`, `ChatPermissions`, `InputMediaPhoto`…) è una classe in `Bazzastyle\BazzaBot\Types\`: `readonly`, con un parametro di costruttore per campo (da costruire con argomenti nominati) e implementa `\JsonSerializable`. I metodi tipizzati generati li accettano direttamente al posto dell'array grezzo:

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

Un array associativo grezzo è sempre accettato come alternativa (utile per campi non ancora modellati o per chi preferisce costruirlo a mano): ogni parametro tipizzato con un Type accetta anche `array`. Gli oggetti annidati vengono serializzati ricorsivamente da `json_encode()`.

I tipi "astratti" della specifica (es. `InputMedia`, `ChatMember`, `BotCommandScope`, che nella documentazione ufficiale sono "must be one of…") diventano **interfacce marker PHP** (`interface InputMedia extends \JsonSerializable {}`) implementate dalle classi concrete (`InputMediaPhoto`, `InputMediaVideo`…): un parametro tipizzato `InputMedia|array` accetta qualunque variante.

### Upload di file: `InputFile`

`Bazzastyle\BazzaBot\Http\InputFile` incapsula un file locale: il client lo rileva e invia la richiesta come `multipart/form-data`.

```php
use Bazzastyle\BazzaBot\Http\InputFile;

$bot->client->sendDocument(
    chat_id: $chatId,
    document: new InputFile(__DIR__ . '/report.pdf', 'rapporto-dicembre.pdf'),
    caption: 'Ecco il report',
);
```

Se il file non esiste o non è leggibile il costruttore lancia `ConfigException`. Per file già su Telegram usa il `file_id`, per file remoti l'URL.

## Risposte tipizzate

I Tipi descrivono ciò che invii, ma anche ciò che ricevi. Ogni metodo generato sa cosa restituisce Telegram e `value()` te lo consegna già tipizzato:

```php
$message = $bot->client->sendMessage(chat_id: $chatId, text: 'Ciao')->value();   // Message
$message->message_id;                    // int
$message->chat->type;                    // Chat, non stdClass
$message->entities;                      // list<MessageEntity>

$admins = $bot->client->getChatAdministrators(chat_id: $groupId)->value();       // list<ChatMember>
foreach ($admins as $admin) {
    if ($admin instanceof ChatMemberOwner) { /* creatore */ }
    if ($admin instanceof ChatMemberAdministrator) { $admin->can_delete_messages; }
}

$bot->client->deleteMessage(chat_id: $chatId, message_id: 5)->value();           // bool
$bot->client->getChatMemberCount(chat_id: $groupId)->value();                    // int

// Dentro un handler:
$context->update->getMessage(); // ?Message (anche il messaggio a cui è allegata una callback_query)
$context->update->getFrom();    // ?User
$context->update->getChat();    // ?Chat
```

- Il tipo è anche nel docblock (`@return TelegramResponse<Message>`, `TelegramResponse<list<ChatMember>>`), quindi PHPStan e l'IDE lo conoscono; la firma nativa resta `TelegramResponse`, perciò nulla cambia per il codice esistente. Un metodo che può rispondere in due modi (`editMessageText`: `Message` oppure `true`) restituisce quello arrivato.
- `value()` lancia `TelegramApiException` se la risposta non è `ok` (come `throwIfError()`) e `HydrationException` se il risultato non ha la forma documentata. Il risultato grezzo resta in `$response->result`. Per un metodo che il framework non conosce (una `call()` per un metodo di una Bot API più recente) `value()` restituisce il risultato decodificato.
- `resultAs($class)` e `resultListAs($class)` restano per chi vuole scegliere la classe.
- L'idratazione è ricorsiva: oggetti annidati (`$message->chat`), **liste** anche di liste (`$message->entities`, `$markup->inline_keyboard[0][0]`) e **tipi astratti** (`MessageOrigin`, `ChatMember`, `ReactionType`, `TransactionPartner`…), la cui classe concreta è scelta dal campo discriminante (`type`, `status` o `source`). Serializzare il risultato con `json_encode()` restituisce lo stesso payload.
- Restano array associativi: un valore astratto con discriminante assente o **sconosciuto** (una variante aggiunta da una Bot API più recente: il tuo codice non si rompe), e i due tipi astratti senza discriminante (`InlineQueryResult`, `InputMessageContent`). `MaybeInaccessibleMessage` (il `message` di una `CallbackQuery`, `pinned_message`) si distingue dal campo `date`: `0` dà un `InaccessibleMessage`, altrimenti un `Message`. I campi che la tua versione dei Tipi non conosce vengono ignorati.
- Le tabelle usate (cosa restituisce ogni metodo, quali campi sono liste, quale discriminante) sono in `src/Http/TypeRegistry.php`, generato da `tools/generate-registry.php`; un test ne verifica la coerenza con Tipi e metodi, così una rigenerazione parziale non passa inosservata.

## Gestire gli errori API

```php
use Bazzastyle\BazzaBot\Exception\TelegramApiException;

$response = $bot->client->sendMessage(chat_id: $chatId, text: 'Ciao');
if (!$response->ok) {
    $bot->logger->warning('Invio fallito: {d}', ['d' => $response->description]);
}

try {
    $bot->client->deleteMessage(chat_id: $chatId, message_id: 5)->throwIfError();
} catch (TelegramApiException $e) {
    $e->getMethod();     // "deleteMessage"
    $e->getResponse();   // TelegramResponse completo
    $e->getParams();     // parametri inviati (mai il token)
}
```

Per gli errori di rete, i 5xx e i 429 vedi i [retry automatici](reliability.md#errori-telegram-5xx-gruppi-migrati-utenti-che-bloccano-il-bot).

## Compatibilità delle firme

La specifica Telegram può cambiare tra una versione e l'altra l'ordine dei campi o quali sono obbligatori (la Bot API 10.5.0 ha reso `chat_id` opzionale: un `sendMessage($chatId, 'testo')` posizionale avrebbe passato `$chatId` come testo). `tests/Fixtures/method-signatures.json` registra la firma di tutti i metodi generati e `tools/check-signatures.php` (e `SignatureCompatibilityTest`, in CI) la confrontano con quella corrente. Segnalano come **breaking**: metodo rimosso, parametro rimosso o spostato, parametro che diventa obbligatorio o che accetta meno tipi, nuovo parametro obbligatorio, tipo di ritorno cambiato. Sono invece compatibili: nuovi metodi, nuovi parametri opzionali **in coda**, un parametro da obbligatorio a opzionale, un tipo che si allarga.

Per i parametri resta comunque meglio usare sempre gli argomenti nominati (`chat_id: $id`), che non dipendono dall'ordine.

Se una rottura è voluta va rilasciata come versione major; dopo averla esaminata, registra la nuova baseline con `php tools/snapshot-signatures.php` (o `composer snapshot-signatures`) e committala insieme alla rigenerazione.

## Aggiornare metodi e types quando esce una nuova versione delle Bot API

`src/Http/GeneratedMethods.php` e ogni classe/interfaccia di `src/Types/` sono generati automaticamente da `tools/generate-methods.php` e `tools/generate-types.php` a partire dalla specifica leggibile da macchina mantenuta dalla community in [davtur19/TuriBotGen](https://github.com/davtur19/TuriBotGen), allineata a ogni release ufficiale della Bot API. Per rigenerare tutto dopo un aggiornamento di Telegram:

```bash
php tools/generate-api.php   # equivale a: generate-types.php + generate-methods.php + generate-registry.php
composer dump-autoload       # solo se sono stati aggiunti nuovi Tipi (nuove classi)
composer test
```

Dopo la rigenerazione `generate-api.php` lancia da sé `tools/check-signatures.php` ed esce con codice 1 se trova modifiche che romperebbero i chiamanti. `composer regenerate` fa tutto in sequenza: rigenera, controlla le firme ed esegue i test.

I comandi riscrivono completamente i file generati (in `src/Types/` vengono cancellati solo i file con l'intestazione "AUTO-GENERATED", per non toccare per errore eventuali file aggiunti a mano): rivedi il diff prima di committare. **Non modificare mai a mano i file generati**: le modifiche andrebbero perse alla rigenerazione successiva. Nel repository, il workflow `regenerate-api.yml` lo fa ogni lunedì e apre una pull request.
