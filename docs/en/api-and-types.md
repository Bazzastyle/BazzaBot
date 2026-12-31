[← README](../../README.en.md) · [🇮🇹 Italiano](../api-and-types.md) · 🇬🇧 English

# Telegram API and types

## Covering the entire API

Every Bot API method is available as a typed PHP method of `TelegramClient`, to be called **always with named arguments**: the signature follows the Telegram spec, which can reorder parameters between versions (see [Versions](../../VERSIONING.en.md)).

```php
$bot->client->sendMessage(chat_id: $chatId, text: 'Hello', parse_mode: 'HTML');

$bot->client->promoteChatMember(
    chat_id: $chatId,
    user_id: $userId,
    can_delete_messages: true,
);
```

For a method added by Telegram after the last regeneration (so not yet in `src/Http/GeneratedMethods.php`) use `call()` with an explicit array:

```php
$bot->client->call('someBrandNewMethod', ['chat_id' => $chatId]);
```

The magic `__call()` also works, with named arguments as on the generated methods (or with a single array):

```php
$bot->client->someBrandNewMethod(chat_id: $chatId, flag: true);
$bot->client->someBrandNewMethod(['chat_id' => $chatId]);
```

Positional arguments (or ones mixed with named ones) are rejected with `BadMethodCallException`: without a generated signature there is no name to give the parameter.

## `TelegramResponse`

Every call returns a `TelegramResponse` (even on an API error: it does **not** throw by itself).

| Member | Description |
|---|---|
| `->ok` | `bool` — outcome declared by Telegram |
| `->result` | raw decoded result |
| `->description`, `->errorCode` | error details (`?string`, `?int`) |
| `->parameters` | `?array` — response parameters (`retry_after`, `migrate_to_chat_id`) |
| `->method` | `?string` — the method that produced the response |
| `value()` | **typed** result (see below); throws `TelegramApiException` if `!ok` |
| `resultAs($class)` / `resultListAs($class)` | hydrate into a class of your choice |
| `throwIfError()` | throws `TelegramApiException` if `!ok`, otherwise returns the response |
| `getRetryAfter()` / `isRateLimited()` | 429 handling |
| `isServerError()` | 5xx response |
| `getMigrateToChatId()` | id of the new supergroup after a migration |
| `isBotBlocked()` / `isChatUnavailable()` / `isRecipientUnreachable()` | unreachable recipient |

## Using Types as objects instead of arrays

Every Bot API object (`InlineKeyboardMarkup`, `InlineKeyboardButton`, `ReplyParameters`, `ChatPermissions`, `InputMediaPhoto`…) is a class in `Bazzastyle\BazzaBot\Types\`: `readonly`, with one constructor parameter per field (build them with named arguments), implementing `\JsonSerializable`. The generated typed methods accept them directly in place of the raw array:

```php
use Bazzastyle\BazzaBot\Types\InlineKeyboardButton;
use Bazzastyle\BazzaBot\Types\InlineKeyboardMarkup;

$markup = new InlineKeyboardMarkup(inline_keyboard: [
    [
        new InlineKeyboardButton(text: 'Menu', callback_data: 'menu:main'),
        new InlineKeyboardButton(text: 'Website', url: 'https://example.com'),
    ],
]);

$bot->client->sendMessage(chat_id: $chatId, text: 'Choose:', reply_markup: $markup);
```

A raw associative array is still always accepted as an alternative (useful for fields not yet modeled or for those who prefer to build it by hand): every parameter typed against a Type also accepts `array`. Nested objects are serialized recursively by `json_encode()`.

The "abstract" types of the spec (e.g. `InputMedia`, `ChatMember`, `BotCommandScope`, which in the official documentation are "must be one of…") become **PHP marker interfaces** (`interface InputMedia extends \JsonSerializable {}`) implemented by the concrete classes (`InputMediaPhoto`, `InputMediaVideo`…): a parameter typed `InputMedia|array` accepts any variant.

### File uploads: `InputFile`

`Bazzastyle\BazzaBot\Http\InputFile` wraps a local file: the client detects it and sends the request as `multipart/form-data`.

```php
use Bazzastyle\BazzaBot\Http\InputFile;

$bot->client->sendDocument(
    chat_id: $chatId,
    document: new InputFile(__DIR__ . '/report.pdf', 'december-report.pdf'),
    caption: 'Here is the report',
);
```

If the file does not exist or is not readable the constructor throws `ConfigException`. For files already on Telegram use the `file_id`, for remote files the URL.

## Typed responses

Types describe what you send, but also what you receive. Every generated method knows what Telegram returns, and `value()` hands it to you already typed:

```php
$message = $bot->client->sendMessage(chat_id: $chatId, text: 'Hi')->value();     // Message
$message->message_id;                    // int
$message->chat->type;                    // Chat, not stdClass
$message->entities;                      // list<MessageEntity>

$admins = $bot->client->getChatAdministrators(chat_id: $groupId)->value();       // list<ChatMember>
foreach ($admins as $admin) {
    if ($admin instanceof ChatMemberOwner) { /* creator */ }
    if ($admin instanceof ChatMemberAdministrator) { $admin->can_delete_messages; }
}

$bot->client->deleteMessage(chat_id: $chatId, message_id: 5)->value();           // bool
$bot->client->getChatMemberCount(chat_id: $groupId)->value();                    // int

// Inside a handler:
$context->update->getMessage(); // ?Message (also the message a callback_query is attached to)
$context->update->getFrom();    // ?User
$context->update->getChat();    // ?Chat
```

- The type is also in the docblock (`@return TelegramResponse<Message>`, `TelegramResponse<list<ChatMember>>`), so PHPStan and the IDE know it; the native signature remains `TelegramResponse`, which is why nothing changes for existing code. A method that can respond in two ways (`editMessageText`: `Message` or `true`) gives whichever arrived.
- `value()` throws `TelegramApiException` if the response is not `ok` (like `throwIfError()`) and `HydrationException` if the result does not have the documented shape. The raw result remains in `$response->result`. For a method the framework does not know (a `call()` for a newer Bot API method) `value()` returns the decoded result.
- `resultAs($class)` and `resultListAs($class)` remain for those who want to choose the class.
- Hydration is recursive: nested objects (`$message->chat`), **lists** including lists of lists (`$message->entities`, `$markup->inline_keyboard[0][0]`) and **abstract types** (`MessageOrigin`, `ChatMember`, `ReactionType`, `TransactionPartner`…), whose concrete class is chosen from the discriminating field (`type`, `status` or `source`). Serializing the result with `json_encode()` gives back the same payload.
- These remain associative arrays: an abstract value with a missing or **unknown** discriminator (a variant added by a newer Bot API: your code does not break), and the two abstract types without a discriminator (`InlineQueryResult`, `InputMessageContent`). `MaybeInaccessibleMessage` (the `message` of a `CallbackQuery`, `pinned_message`) is told apart by the `date` field: `0` gives an `InaccessibleMessage`, anything else a `Message`. Fields your version of the Types does not know are ignored.
- The tables used (what each method returns, which fields are lists, which discriminator) are in `src/Http/TypeRegistry.php`, generated by `tools/generate-registry.php`; a test checks it is consistent with Types and methods, so a partial regeneration does not go unnoticed.

## Handling API errors

```php
use Bazzastyle\BazzaBot\Exception\TelegramApiException;

$response = $bot->client->sendMessage(chat_id: $chatId, text: 'Hi');
if (!$response->ok) {
    $bot->logger->warning('Send failed: {d}', ['d' => $response->description]);
}

try {
    $bot->client->deleteMessage(chat_id: $chatId, message_id: 5)->throwIfError();
} catch (TelegramApiException $e) {
    $e->getMethod();     // "deleteMessage"
    $e->getResponse();   // the full TelegramResponse
    $e->getParams();     // parameters sent (never the token)
}
```

For network errors, 5xx and 429 see the [automatic retries](reliability.md#telegram-errors-5xx-migrated-groups-users-who-block-the-bot).

## Signature compatibility

The Telegram spec can change between versions the order of the fields or which ones are required (Bot API 10.5.0 made `chat_id` optional: a positional `sendMessage($chatId, 'text')` would have passed `$chatId` as the text). `tests/Fixtures/method-signatures.json` records the signature of all the generated methods, and `tools/check-signatures.php` (and `SignatureCompatibilityTest`, in CI) compare them with the current one. They flag as **breaking**: removed method, removed or moved parameter, parameter that becomes required or accepts fewer types, new required parameter, changed return type. Compatible instead: new methods, new optional parameters **at the end**, a parameter going from required to optional, a type that widens.

For parameters it is still best to always use named arguments (`chat_id: $id`), which do not depend on order.

If a break is intended it must be released as a major version; after reviewing it, record the new baseline with `php tools/snapshot-signatures.php` (or `composer snapshot-signatures`) and commit it together with the regeneration.

## Updating methods and types when a new Bot API version is released

`src/Http/GeneratedMethods.php` and every class/interface in `src/Types/` are generated automatically by `tools/generate-methods.php` and `tools/generate-types.php` from the machine-readable spec maintained by the community at [davtur19/TuriBotGen](https://github.com/davtur19/TuriBotGen), kept aligned with every official Bot API release. To regenerate everything after a Telegram update:

```bash
php tools/generate-api.php   # equivalent to: generate-types.php + generate-methods.php + generate-registry.php
composer dump-autoload       # only if new Types (new classes) were added
composer test
```

After regeneration `generate-api.php` runs `tools/check-signatures.php` by itself and exits with code 1 if it finds changes that would break callers. `composer regenerate` does everything in sequence: regenerates, checks the signatures and runs the tests.

The commands completely rewrite the generated files (in `src/Types/` only files with the "AUTO-GENERATED" header are deleted, so as not to touch any file added by hand by mistake): review the diff before committing. **Never edit the generated files by hand**: the changes would be lost on the next regeneration. In the repository, the `regenerate-api.yml` workflow does this every Monday and opens a pull request.
