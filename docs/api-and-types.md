[← README](../README.md) · 🇮🇹 Italiano · [🇬🇧 English](en/api-and-types.md)

# API di Telegram e tipi

## Coprire l'intera API Telegram

Ogni metodo delle Bot API è disponibile come metodo PHP tipizzato, da chiamare **sempre con
argomenti con nome** (named arguments): la firma segue la specifica di Telegram, che può cambiare l'ordine dei parametri
tra una versione e l'altra (vedi [VERSIONING.md](../VERSIONING.md)):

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

## Usare i Types come oggetti invece di array

Ogni oggetto delle Bot API (`InlineKeyboardMarkup`, `InlineKeyboardButton`, `ReplyParameters`,
`ChatPermissions`, `InputMediaPhoto`, ...) è una classe in `Bazzastyle\BazzaBot\Types\`: readonly,
con un parametro del costruttore per ogni campo (da costruire con argomenti con nome),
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

### Aggiornare metodi e types quando esce una nuova versione delle Bot API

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

## Risposte tipizzate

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
  una Bot API più nuova: il tuo codice non si rompe), e i due tipi astratti senza discriminante (`InlineQueryResult`,
  `InputMessageContent`). `MaybeInaccessibleMessage` (il `message` di una `CallbackQuery`, `pinned_message`) si distingue
  dal campo `date`: `0` dà un `InaccessibleMessage`, altrimenti un `Message`. I campi che la tua versione dei Types non conosce vengono ignorati.
- Le tabelle usate (cosa restituisce ogni metodo, quali campi sono liste, quale discriminante) sono in
  `src/Http/TypeRegistry.php`, generato da `tools/generate-registry.php`; un test controlla che sia coerente con
  Types e metodi, così una rigenerazione parziale non passa inosservata.

## Compatibilità delle firme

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
