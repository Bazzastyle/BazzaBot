[← README](../../README.en.md) · [🇮🇹 Italiano](../configuration.md) · 🇬🇧 English

# Configuration

All configuration comes from a `.env` file (plus any real environment variables). The full template is `examples/.env.example`.

## How the `.env` is read

`Bazzastyle\BazzaBot\Config\Env` is a minimal, dependency-free `.env` parser: it supports `KEY=value`, single/double quotes, `#` comments and blank lines. There is **no** variable interpolation, on purpose.

- Inline ` #` comments are stripped only from values **without quotes**.
- If a value contains `#` (e.g. `COMMAND_PREFIXES=/,.,#`) write it with no space before the `#`, or inside double quotes: `COMMAND_PREFIXES="/, ., #"`.
- A **real** environment variable (`getenv`) takes precedence over the value in the file: handy for secrets injected by Docker/systemd.

```php
use Bazzastyle\BazzaBot\Config\Config;

$config = Config::fromEnvFile(__DIR__ . '/.env');

$config->getString('APP_LOG_PATH', 'var/bot.log');   // ?string
$config->getInt('RATE_LIMIT_GLOBAL_PER_SECOND', 30);  // ?int
$config->getBool('APP_DEBUG', false);                 // bool
$config->has('DB_DRIVER');                            // bool
$config->require('TELEGRAM_BOT_TOKEN');               // mixed, ConfigException if missing
```

## Variable reference

### Telegram

| Variable | Default | Description |
|---|---|---|
| `TELEGRAM_BOT_TOKEN` | — | Token from @BotFather. **Required**, unless the token is passed to `Bot::fromEnvFile($path, $token)` (several bots, same code). |
| `TELEGRAM_API_ENDPOINT` | `https://api.telegram.org/bot` | API base URL (useful for a local Bot API server). Must end with `/bot`. |
| `TELEGRAM_UPDATE_MODE` | `polling` | Listed in `.env.example` as a reminder: the framework **does not read it**, the entrypoint (`webhook.php` or `poll.php`) decides the mode. |
| `TELEGRAM_RETRY_SERVER_ERRORS` | `true` | Retries 5xx responses. Set `false` to avoid the (rare) risk of a double send. |

### Webhook

| Variable | Default | Description |
|---|---|---|
| `TELEGRAM_WEBHOOK_SECRET` | — | Secret compared with `hash_equals()` against the `X-Telegram-Bot-Api-Secret-Token` header. If empty the webhook is **not authenticated** (a warning is logged). Generate one: `php -r "echo bin2hex(random_bytes(32));"` |
| `TELEGRAM_ALLOWED_IP_CHECK` | `false` | Requires the source IP to be inside Telegram's ranges (`149.154.160.0/20`, `91.108.4.0/22`). The IP must be passed explicitly to `handleWebhook(sourceIp: …)`. |
| `WEBHOOK_MAX_RETRIES` | `3` | Maximum redeliveries of an update whose handler fails. `0` = discard on first error, `-1` = unlimited. |
| `WEBHOOK_DEDUP_TTL` | `21600` | Seconds a handled `update_id` is remembered (6 hours). `0` disables deduplication. |

### Routing and administrators

| Variable | Default | Description |
|---|---|---|
| `COMMAND_PREFIXES` | `/` | Comma-separated command prefixes, e.g. `/,.,#`. |
| `ADMINS` | empty | Comma-separated numeric Telegram user IDs; they populate `$bot->admins`. |

### Rate limit

| Variable | Default | Description |
|---|---|---|
| `RATE_LIMIT_GLOBAL_PER_SECOND` | `30` | Global messages per second. |
| `RATE_LIMIT_CHAT_PER_SECOND` | `1` | Messages per second for a single chat. |
| `RATE_LIMIT_GROUP_PER_MINUTE` | `20` | Messages per minute for a group. |
| `RATE_LIMIT_STORAGE` | `memory` | `memory` (polling) or `file` (webhook + PHP-FPM, state shared across processes). |
| `RATE_LIMIT_STORAGE_PATH` | `<APP_LOG_PATH folder>/rate_limit_<id>.json` | Only with `file`. The folder must be writable. |

### Logging

| Variable | Default | Description |
|---|---|---|
| `APP_DEBUG` | `false` | `true` lowers the log level to `debug` (otherwise `info`). |
| `APP_LOG_PATH` | `var/bot.log` | Log file. With rotation on it becomes `var/bot-YYYY-MM-DD.log`. |
| `LOG_RETENTION_DAYS` | `7` | Days of logs kept (today included). `0` = no rotation. |
| `APP_TIMEZONE` | `UTC` | Listed in `.env.example`, but `Bot::fromEnvFile()` does **not** call `date_default_timezone_set()`: set the timezone in your `bootstrap.php` (`date_default_timezone_set($bot->config->getString('APP_TIMEZONE', 'UTC'));`) or in `php.ini`. The log day boundary follows PHP's timezone. |
| `TELEGRAM_LOG_CHAT_ID` | empty | Chat that receives logs of level ≥ `TELEGRAM_LOG_LEVEL`. Empty = disabled. |
| `TELEGRAM_LOG_LEVEL` | `critical` | Minimum PSR-3 level sent to Telegram. |

### Database

| Variable | Default | Description |
|---|---|---|
| `DB_DRIVER` | empty | `mysql`, `pgsql` or `sqlite`. Empty = no connection (`$bot->database` is `null`). |
| `DB_HOST` / `DB_PORT` | `127.0.0.1` / `3306` (mysql), `5432` (pgsql) | Host and port. **With sqlite `DB_HOST` holds the file path** (or `:memory:`). |
| `DB_NAME` | — | Database name (mysql/pgsql). |
| `DB_USER` / `DB_PASSWORD` | — | Credentials. |
| `DB_CHARSET` | `utf8mb4` | Connection charset. |

## Several bots, one `.env`

Leave `TELEGRAM_BOT_TOKEN` empty in the shared `.env` and pass the token per request: `Bot::fromEnvFile($path, $_GET['api'] ?? null)`. See [Multiple bots, same code](webhook.md#multiple-bots-same-code-a-single-shared-webhookphp).

File-based state (rate limit, failure counters, deduplication) uses a suffix derived from a **hash** of the token: bots sharing the `.env` never mix, and the token never appears in a path.

## What `Bot::fromEnvFile()` does

1. Reads the `.env` (`Config`).
2. Builds the `FileLogger` (`debug` level if `APP_DEBUG`, otherwise `info`; daily rotation).
3. Picks the rate limiter (`memory` or `file`).
4. If `TELEGRAM_LOG_CHAT_ID` is set, adds a `TelegramLogHandler` with a **dedicated** client that only logs to file (prevents notification loops during a Telegram outage) and combines them in a `MultiLogger`.
5. Builds the `TelegramClient`, the `Router` (with the prefixes), the `AdminList` and the `WebhookValidator`.
6. Opens the database connection only if `DB_DRIVER` is set.

The public properties of `Bot` are: `config`, `logger`, `client`, `router`, `database` (nullable), `admins`.
