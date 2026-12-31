[← README](../../README.en.md) · [🇮🇹 Italiano](../webhook.md) · 🇬🇧 English

# Webhook and polling

The same handlers work in both modes: only the entrypoint changes.

| | Webhook | Long polling |
|---|---|---|
| Entrypoint | `webhook.php` (HTTP, PHP-FPM) | `poll.php` (CLI, persistent process) |
| Call | `$bot->handleWebhook(...)` | `$bot->runPolling(...)` |
| Recommended rate limit | `RATE_LIMIT_STORAGE=file` | `memory` (default) |
| Deduplication / redelivery cap | yes (`WEBHOOK_DEDUP_TTL`, `WEBHOOK_MAX_RETRIES`) | not needed: the `getUpdates` offset prevents repeats |
| Authentication | secret token + optional IP allowlist | not applicable |

## Webhook: `handleWebhook()`

```php
$status = $bot->handleWebhook(
    rawBody: null,                                              // default: php://input
    secretHeader: $_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? null,
    sourceIp: $_SERVER['REMOTE_ADDR'] ?? null,                  // used only if TELEGRAM_ALLOWED_IP_CHECK=true
);
```

It returns the **HTTP status that was sent**. The flow is:

1. Validates the secret token (`hash_equals()`, constant time) and, if enabled, the source IP → **401** if invalid.
2. Empty body or invalid JSON → **400**.
3. If the `update_id` was already handled (or is being handled in another process) → **200** without running any handler.
4. Runs `Router::dispatch()`. Success → **200**.
5. An exception in a handler → **500** (Telegram redelivers the update) until `WEBHOOK_MAX_RETRIES` is exhausted; then the update is discarded with a `critical` log and acknowledged with **200**.

It never exposes internal error details in the response.

> **Security:** the source IP must be passed explicitly and never read automatically from spoofable headers (`X-Forwarded-For`). Behind Cloudflare use `HTTP_CF_CONNECTING_IP`, otherwise `REMOTE_ADDR`. The allowlist covers Telegram's official IPv4 ranges (`149.154.160.0/20`, `91.108.4.0/22`).

### Webhook setup web page (`examples/setup.php`)

`examples/setup.php` is a web page (Bootstrap + select2, no server-side dependencies) to set or remove the webhook of the bot configured in `examples/.env` — **one bot at a time**.

1. Copy `examples/.env.example` to `examples/.env` (if you have not already for `bootstrap.php`).
2. Open `setup.php` in the browser: it pre-fills token/URL/secret from the `.env` and shows the current webhook status (registered URL, pending updates, last error). The token can be overwritten by hand in the form.
3. Set the URL, certificate (optional, for self-signed), IP, max connections, the update types to receive and a secret token, then press the "Set" button (or "Remove").

The page uses `TelegramClient::setWebhook()`, `deleteWebhook()` and `getWebhookInfo()` — the same classes as the framework.

> **Security:** anyone who can reach this page can change the bot's webhook. Do not expose it unprotected: set the environment variable `SETUP_ACCESS_TOKEN` to require `?access_token=...` on every request, restrict access in the webserver/by IP, or delete the file after use.

You can also set it from code:

```php
$bot->client->setWebhook(
    url: 'https://example.com/webhook.php',
    secret_token: $bot->config->getString('TELEGRAM_WEBHOOK_SECRET'),
    allowed_updates: ['message', 'callback_query', 'my_chat_member'],
    max_connections: 40,
);
```

## Multiple bots, same code (a single shared `webhook.php`)

The framework supports the case of **a single `webhook.php`** deployed once and serving N distinct bots, told apart by the token passed in the webhook URL (`$_GET['api']`).

1. A single shared `.env` holds the common configuration (secret token, database, rate limit, prefixes…) and **leaves `TELEGRAM_BOT_TOKEN` empty**.
2. For each bot you set the webhook pointing to the same file with that bot's token in the query string: `https://yourhost/webhook.php?api=<bot-token>` (you can do it with `examples/setup.php`, typing this URL in the "URL" field).
3. `Bot::fromEnvFile()` accepts an optional second parameter, the token to use instead of the one in `.env`; `examples/bootstrap.php` already passes it from `$_GET['api']`:

```php
$bot = Bot::fromEnvFile(__DIR__ . '/.env', $_GET['api'] ?? null);
```

When Telegram calls `webhook.php?api=<token>`, that token builds the `TelegramClient` of that single request (replies come from the right bot), while secret token, database, rate limit and logging stay those of the shared `.env`. In polling (`poll.php`, CLI) `$_GET` is always empty and the `.env` token is used.

> **Security:** the secret token (`TELEGRAM_WEBHOOK_SECRET`, verified with `hash_equals()` independently of `?api=`) remains the only real barrier: it must be the same for all bots sharing the `.env`. The value of `?api=` is not validated: it only chooses which token to reply with, it does not authorize the request.

## Updates that fail in the webhook

If a handler throws an exception, `handleWebhook()` responds 500 and Telegram **redelivers the same update**: useful for a momentary failure (database down for a second), but an update that always makes the code fail would repeat forever. `WEBHOOK_MAX_RETRIES` (default `3`) limits redeliveries: until the budget is exhausted it responds 500, then the update is written to the log as discarded (level `critical`) and acknowledged with 200.

| `WEBHOOK_MAX_RETRIES` | Behavior |
|---|---|
| `3` (default) | up to 3 redeliveries, then discard |
| `0` | no redelivery: discard on the first error |
| `-1` | unlimited (previous behavior) |

The counters are small files in `<APP_LOG_PATH folder>/webhook_failures_<bot-id>/`, shared across processes and cleaned up after 24 hours; they reset as soon as the update succeeds. If the folder is not writable the limit is disabled with a warning in the log instead of stopping the webhook. Outside `Bot` it is used by passing a `Webhook\FailureTracker` to the `WebhookHandler` constructor.

In polling, an update whose handler fails is written to the log (with its `update_id`) and skipped.

## Webhook idempotency

Telegram can deliver the same `update_id` twice (a retry after a slow response, two deliveries in parallel). With `WEBHOOK_DEDUP_TTL` (default 21600 seconds, `0` disables) an update already handled, or being handled in another process, is acknowledged with 200 **without running any handler**. The state lives in small files with `flock` (`webhook_updates_<bot>/`), shared across PHP-FPM processes.

- An update whose handler throws an exception is **not** marked as handled: the redelivery Telegram requests (500) is executed. It becomes so when it succeeds, or when it exhausts the `WEBHOOK_MAX_RETRIES` budget and is discarded.
- If the process dies midway (fatal error, timeout) the claim is released by the shutdown function; if it dies without being able to (`kill -9`, out of memory) the claim expires after 60 seconds.
- If the state cannot be read or written the update goes through anyway: better to handle it twice than to lose it.

## Long polling: `runPolling()`

```php
$bot->runPolling(__DIR__ . '/var/polling.offset');
```

- Calls `getUpdates` in a loop (30 s timeout, up to 100 updates at a time) and forwards every update to the same `Router`.
- The offset is saved to a file atomically (temp file + rename) after every update: a restart resumes where it left off. With no argument the file is `polling.offset` next to the log.
- With `ext-pcntl` installed, SIGINT/SIGTERM stop the loop cleanly.
- A handler that throws is logged and the update skipped; the loop keeps going.
- Before using polling, delete any active webhook (`$bot->client->deleteWebhook()`).

To customize (limit, timeout, `allowed_updates`) build `Polling\PollingRunner` directly:

```php
use Bazzastyle\BazzaBot\Polling\PollingRunner;

(new PollingRunner(
    client: $bot->client, router: $bot->router, logger: $bot->logger,
    offsetStoragePath: __DIR__ . '/var/polling.offset',
    limit: 100, timeout: 30, allowedUpdates: ['message', 'callback_query'],
))->run();
```

To keep it always on use a process manager (systemd, Supervisor) with automatic restart.
