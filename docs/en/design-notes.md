[← README](../../README.en.md) · [🇮🇹 Italiano](../design-notes.md) · 🇬🇧 English

# Design notes


- No `exit()`/network calls inside the database layer: errors always bubble up as
  `DatabaseException`.
- The default rate limiter (`RATE_LIMIT_STORAGE=memory`) keeps the buckets in process memory: it is correct for
  polling but not for webhook + PHP-FPM, where `RATE_LIMIT_STORAGE=file` is needed (see [Rate limit shared across processes](reliability.md#rate-limit-shared-across-processes)).
- The webhook IP allowlist is optional and disabled by default: the source IP must be passed
  explicitly by whoever integrates the framework, never read automatically from spoofable headers.
- The Telegram logger (`TelegramLogHandler`) uses a dedicated client connected only to the file
  logger, to prevent a prolonged Telegram outage from triggering a loop of failed notifications
  that log each other.
