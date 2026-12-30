[← README](../../README.en.md) · [🇮🇹 Italiano](../webhook.md) · 🇬🇧 English

# Webhook and polling

## Webhook setup web page

`examples/setup.php` is a web page (Bootstrap + select2, no extra server-side
dependencies) to set/remove the webhook of the bot configured in `examples/.env` (the same file
used by `bootstrap.php`) — **one bot at a time**, it is not meant to manage multiple tokens from the
same source code:

1. Copy `examples/.env.example` to `examples/.env` (if you have not already done so for `bootstrap.php`).
2. Open `setup.php` in the browser: it pre-fills token/URL/secret from `examples/.env` and shows the current
   webhook status (registered URL, pending updates, last error). The token
   can still be overwritten by hand in the form (e.g. for a quick test).
3. Set the URL, certificate (optional, for self-signed), IP, max connections, the update types
   to receive and a secret token, then press "Set" (or "Remove" to delete the webhook).

The page uses `TelegramClient::setWebhook()`/`deleteWebhook()`/`getWebhookInfo()` (the same
classes as the framework, not a separate HTTP client).

To configure **multiple bots** sharing the same `webhook.php` (see the next section
[Multiple bots, same code](#multiple-bots-same-code-a-single-shared-webhookphp)), use this page once for each token, setting as URL
`.../webhook.php?api=<bot token>` — the page itself remains single-bot, only the URL
you type in the "URL" field changes.

> Security: anyone who can access this page can change the webhook of the bot configured in
> `examples/.env`. Do not expose it publicly without protection — set the environment variable
> `SETUP_ACCESS_TOKEN` to require `?access_token=...` on every request, or restrict
> access via webserver/IP, or delete the file after use.

## Multiple bots, same code (a single shared webhook.php)

The framework supports the case of **a single `webhook.php` deployed only once**, serving N
distinct bots, telling them apart by the token passed in the webhook URL — just read
`$_GET['api']` in the entrypoint (see `examples/bootstrap.php`).

How it works:

1. A single shared `.env` contains the configuration common to all bots (secret token,
   database, rate limit, command prefixes, ...) and **leaves `TELEGRAM_BOT_TOKEN` empty**.
2. For each bot, you set the webhook on Telegram pointing to the same file, with that
   bot's token in the query string: `https://yourhost/webhook.php?api=<bot-token>` (you can do it with
   `examples/setup.php`: type this URL in the "URL" field).
3. `Bot::fromEnvFile()` accepts an optional second parameter, the token to use instead of
   the one in `.env`; `examples/bootstrap.php` already passes it automatically from `$_GET['api']`:

```php
// examples/bootstrap.php
$bot = Bot::fromEnvFile(__DIR__ . '/.env', $_GET['api'] ?? null);
```

When Telegram calls `webhook.php?api=<bot-token>`, that token is used to build
the `TelegramClient` of that single request (so the bot's replies come from the
right bot), while secret token, database, rate limit and logging remain those of the shared
`.env`. In polling mode (`poll.php`, CLI) `$_GET` is always empty: the token goes back to being
the one from `.env`, with no changes needed.

> Security: the webhook secret token (`TELEGRAM_WEBHOOK_SECRET`, verified with
> `hash_equals()` independently of `?api=`) remains the only real access barrier — it must
> be the same for all bots sharing the `.env`, set the same way when you
> configure each webhook. The value of `?api=` is not validated against anything: it only serves to
> choose which token to use for replying, not to authorize the request.

## Updates that fail in the webhook

If a handler throws an exception, `handleWebhook()` responds 500 and Telegram **redelivers the same update**: useful for
a momentary failure (database down for a second), but an update that always makes the code fail would repeat
forever. `WEBHOOK_MAX_RETRIES` (default `3`) limits redeliveries: until the budget is exhausted it responds 500,
then the update is written to the log as discarded (level `critical`) and acknowledged with 200.

| `WEBHOOK_MAX_RETRIES` | Behavior |
|---|---|
| `3` (default) | up to 3 redeliveries, then discard |
| `0` | no redelivery: discard on the first error |
| `-1` | unlimited (previous behavior) |

The counters are small files in `<APP_LOG_PATH folder>/webhook_failures_<bot-id>/`, shared across processes and
cleaned up after 24 hours; they reset as soon as the update succeeds. If the folder is not writable the limit is disabled
with a warning in the log instead of stopping the webhook. `handleWebhook()` returns the HTTP status sent. Outside
`Bot` it is used by passing a `Webhook\FailureTracker` to the `WebhookHandler` constructor.

In polling, an update whose handler fails is written to the log (with its `update_id`) and skipped.

## Webhook idempotency

Telegram can deliver the same `update_id` twice (a retry after a slow response, two deliveries in parallel).
With `WEBHOOK_DEDUP_TTL` (default 21600 seconds, `0` disables) an update already handled, or being handled in another
process, is acknowledged with 200 **without running any handler**. The state is in small files with `flock`
(`webhook_updates_<bot>/`), shared across PHP-FPM processes.

- An update whose handler throws an exception is **not** marked as handled: the redelivery that Telegram requests (500) is
  executed. It becomes so when it succeeds, or when it exhausts the `WEBHOOK_MAX_RETRIES` budget and is discarded.
- If the process dies midway (fatal error, timeout) the claim is released by the shutdown function; if it dies
  without being able to do so (`kill -9`, out of memory) the claim expires after 60 seconds.
- If the state cannot be read or written the update goes through anyway: better to handle it twice than to lose it.
- Polling does not need it: the `getUpdates` offset already avoids repetitions.
