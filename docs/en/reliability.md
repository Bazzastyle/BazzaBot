[← README](../../README.en.md) · [🇮🇹 Italiano](../reliability.md) · 🇬🇧 English

# Reliability and limits

## Rate limit shared across processes

With webhook + PHP-FPM every request is a new process: in-memory buckets would always restart full and the limits
would not hold across concurrent requests. With `RATE_LIMIT_STORAGE=file` the state (global bucket, per-chat, per-group and
the 429 penalties) lives in a JSON file protected by `flock`, common to all processes:

```
RATE_LIMIT_STORAGE=file
# optional; default: <folder of APP_LOG_PATH>/rate_limit_<bot-id>.json
RATE_LIMIT_STORAGE_PATH=/var/www/bots/MioBot/var/rate_limit.json
```

The file is per bot (the limits are per token): different bots sharing the same `.env` use different files, named
with a hash of the token (never the token). It contains only recently active chats. If the file cannot be read or locked at
runtime the request goes through without waiting: the safety net remains the handling of 429s in `TelegramClient`. The default
remains `memory` (correct for polling, no behavior change for those who set nothing).

## Concurrent broadcast

```php
foreach ($bot->client->broadcast('sendMessage', $chatIds, ['text' => 'News!']) as $chatId => $response) {
    if (!$response->ok) {
        $bot->logger->warning('Send failed', ['chat_id' => $chatId, 'description' => $response->description]);
    }
}
```

The rate limiter is applied automatically to both single and concurrent calls.

## Log rotation

Logs no longer end up in a single growing file: with `LOG_RETENTION_DAYS` (default **7**) each day has its own file,
`var/bot-2026-12-29.log` for `APP_LOG_PATH=var/bot.log`, and files older than that many days (today included) are deleted.

```dotenv
APP_LOG_PATH=var/bot.log
LOG_RETENTION_DAYS=7   # 0 = no rotation: a single var/bot.log file, as before
```

- There is no `rename`: each process (PHP-FPM or CLI) computes today's file name and writes it with `flock`, so
  several processes together do not step on each other's toes. Cleanup happens when a process creates the file of a new day.
- Only files named exactly `name-YYYY-MM-DD.extension` are deleted, dated from the name and not from the modification
  date. The old `var/bot.log` (and any other file) is never touched: after the update it stays there, and
  you can delete it by hand.
- The day changes according to the PHP timezone, the same one that appears in the log lines.
- If the CLI runs as a different user from PHP-FPM, whoever writes first on a given day creates the file with their own
  permissions: keep the logs folder writable by both (same user, or a common group with `chmod g+ws`), otherwise
  the other cannot write and the lines are silently lost.
- Using `FileLogger` directly: `new FileLogger($path, 'bot', 'info', retentionDays: 7)`; the default is 0 (no rotation).

## Telegram errors: 5xx, migrated groups, users who block the bot

- **5xx**: `TelegramClient::call()` also retries (same `maxRetries` budget as network errors, wait 0.5 s × attempt)
  5xx responses, including those from a proxy with an HTML body. Once the budget is exhausted it returns the failed response.
  Can be disabled with `TELEGRAM_RETRY_SERVER_ERRORS=false`. Careful: a 502/504 can hide a message already
  delivered, which in that case is sent twice.
  The same applies to `callMany()` and `broadcast()`: on each round **only** the failed requests are resent (never those
  that succeeded or got a definitive 4xx error), with the same `maxRetries` budget: network errors (0.2 s × attempt wait),
  5xx (0.5 s × attempt, can be disabled as above) and 429 (the client waits for `retry_after`: for requests with a chat the
  rate limiter takes care of it, for the others the client does). A request still failing after the last round is returned as a
  failed response, never thrown as an exception. Here too a timeout can hide a request that was in fact executed.
- **Group turned into a supergroup**: Telegram responds 400 with `parameters.migrate_to_chat_id`. Register a listener and
  `call()` repeats the request (once) on the new id:

```php
$bot->client->onChatMigrated(function (int|string $old, int $new): void {
    // update the database: the old id is no longer valid
});
```

  Without a listener the failed response is returned unchanged (`$response->getMigrateToChatId()`). `callMany()` and
  `broadcast()` notify the listener but do not resend the message.
- **Unreachable recipient** (user who blocked the bot, deactivated user, bot removed from the group, nonexistent
  chat): `onRecipientUnreachable()` is called by `call()`, `callMany()` and `broadcast()`, and on the response
  there are `isBotBlocked()`, `isChatUnavailable()` and `isRecipientUnreachable()`. A listener that throws
  an exception is logged and ignored.

```php
$bot->client->onRecipientUnreachable(function (int|string $chatId, TelegramResponse $r): void {
    // segna la chat come inattiva ed escludila dai prossimi invii
});
```
