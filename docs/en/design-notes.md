[← README](../../README.en.md) · [🇮🇹 Italiano](../design-notes.md) · 🇬🇧 English

# Design notes

- No `exit()`/network calls inside the database layer: errors always bubble up as `DatabaseException`.
- The default rate limiter (`RATE_LIMIT_STORAGE=memory`) keeps the buckets in process memory: correct for polling but not for webhook + PHP-FPM, where `RATE_LIMIT_STORAGE=file` is needed.
- The webhook IP allowlist is optional and disabled by default: the source IP must be passed explicitly by whoever integrates the framework, never read automatically from spoofable headers.
- The Telegram logger (`TelegramLogHandler`) uses a dedicated client connected only to the file logger, to prevent a prolonged Telegram outage from triggering a loop of failed notifications that log each other.
- No dependency-injection container, no event loop: `Bot` is just sugar over independent pieces.
- Generated code (`Types/`, `GeneratedMethods`, `TypeRegistry`) is never edited by hand; compatibility is guaranteed by snapshots and tests, not by hope.

## Security checklist for your bots

- Always set `TELEGRAM_WEBHOOK_SECRET` (without it the webhook is not authenticated).
- Keep `.env` out of the webroot and out of version control; the `var/` folder must not be web-served.
- Protect `setup.php` with `SETUP_ACCESS_TOKEN` or delete it after use.
- Always use bound parameters (`[name, value, type]`) in queries: never concatenate user input into SQL.
- Check `$bot->admins->isAdmin()` before every privileged command.
- With `TELEGRAM_ALLOWED_IP_CHECK=true` pass `handleWebhook()` the **real** IP for your network topology.
