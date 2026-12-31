# Versions, security and design

## Versioning policy

The package follows [Semantic Versioning](https://semver.org/): `MAJOR.MINOR.PATCH`. From 3.3.0 tags have **three components** (`3.3.0`, not `3.3`).

### What the public API is

Covered by the policy:

- the public classes and methods of `Bot`, `TelegramClient`, `TelegramResponse`, `Router`, `Context`, `Update`, `UpdateType`, `Config`, the database, the rate limiters, the loggers, the exceptions and `InputFile`;
- the environment variables documented in `examples/.env.example`;
- the classes in `src/Types/` and the generated methods, **called with named arguments**.

Not covered: everything that is `private`, the files in `tools/` and `tests/`, the format of the state files (`rate_limit_*.json`, `webhook_failures_*`) and the text of log messages.

### When to bump what

| Change | Version |
|---|---|
| Fixing a bug without changing the API | patch |
| New features, new optional parameters **at the end**, new Bot API version without removals | minor |
| Removal or rename of a public method, a parameter that becomes required, a narrowed accepted type, a different return type, a default change that alters behavior in an incompatible way | **major** |
| New environment variable with a default that keeps the previous behavior | minor |

An intentional behavior change (for example the 5xx retries) goes in the CHANGELOG under **Changed** and, when it can surprise, has an environment variable to return to the previous behavior.

### Generated methods follow Telegram

The methods of `GeneratedMethods` reflect the official specification, and Telegram can change the order of the parameters (with 10.5.0 `chat_id` became optional and `text` moved to first place). For this reason:

- **the only supported usage is with named arguments**: `sendMessage(chat_id: $id, text: 'hi')`. A test (`NamedArgumentsHygieneTest`) prevents the repository's code and examples from doing otherwise;
- changing the order of the parameters or adding new ones **is not a break** for those using named arguments, and ships in a minor release; it must still be listed in the CHANGELOG under **Breaking changes** when it breaks positional calls;
- **removing** a method, a parameter or a type of a Bot API is instead a break: if Telegram announces it in advance, the framework marks it `@deprecated` in a minor release and removes it in the next major; if Telegram removes it without notice, the removal ships in a minor release but is highlighted in the CHANGELOG.

### What the signature check does not see

The signature check looks at declared parameters and types, not at what a method returns at runtime. A change in the **shape of returned values** (for example from arrays to typed objects, as happened to `ObjectHydrator` in 3.6.0) is also a breaking change for whoever reads them, and requires the major version. `HydrationSnapshotTest` (with `tools/snapshot-hydration.php`) guards this second kind of break. Before releasing, always ask: "does code written for the previous version keep working unchanged?".

### Depending on the package

- A series is required with `"bazzastyle/bazzabot": "^4.0"` (accepts 4.x, never 5); to stay on 3 use `^3.8` (or `~3.5.0` to go back before 3.6, see the CHANGELOG).
- The 2.x series is a different framework (namespace `BazzaBot`, based on amphp): `^2.7` never receives 3.x and vice versa.
- The `composer.lock` of the project using the package must point to the same series as the code that runs: if the lock says 2.7 but `vendor/` contains 3.x, a clean `composer install` replaces the code.

### Release procedure

1. Move the entries of `[Unreleased]` under the new version, with a date, and update the links at the bottom of the CHANGELOG.
2. If there are breaks: major version.
3. `composer test`, `composer analyse`, `php tools/check-signatures.php` green.
4. `php tools/snapshot-signatures.php` if the baseline changes, and commit.
5. Three-component annotated tag: `git tag -a 3.3.0 -m "3.3.0"` and `git push origin 3.3.0`. The `release.yml` workflow publishes the GitHub Release.

## Changelog: the main milestones

The full changelog (in [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) format) is in `CHANGELOG.md` / `CHANGELOG.en.md` inside the package.

| Version | Date | Highlights |
|---|---|---|
| **4.3.9** | 2026-12-30 | Fixes the link reference in the CHANGELOG required by `ChangelogTest` (code identical to 4.3.8). |
| 4.3.8 | 2026-12-30 | `release.yml` workflow: publishes the GitHub Release with the CHANGELOG notes. |
| 4.3.7 | 2026-12-30 | 42 tests aimed at surviving mutants: MSI ≈ 88% → ≈ 92%; Infection threshold 90%. |
| 4.3.3 | 2026-12-30 | GitHub Actions pinned to SHAs; Dependabot; `SECURITY.md`; mutation testing with Infection. |
| 4.3.2 | 2026-12-30 | Tests for documented features that had none; coverage 95.3% → 97.6%. |
| 4.3.1 | 2026-12-30 | `DocsParityTest`: IT/EN documentation kept aligned. |
| 4.3.0 | 2026-12-30 | 38 real anonymised updates as fixtures and `RealPayloadsTest`. |
| 4.2.0 | 2026-12-30 | `callMany()`/`broadcast()` also resend network errors and 429s. |
| 4.1.0 | 2026-12-30 | *Live* suite against the real Telegram. |
| **4.0.0** | 2026-12-30 | **Breaking:** `MaybeInaccessibleMessage` no longer stays an array (`Message` or `InaccessibleMessage`). |
| 3.8.0 | 2026-12-30 | Detailed documentation in `docs/` (IT) and `docs/en/` (EN). |
| 3.7.x | 2026-12-30 | English README, MIT `LICENSE`, `callMany()`/`broadcast()` retry 5xx; `.env.example` moved to `examples/`. |
| 3.6.0 | 2026-12-29 | `TelegramResponse::value()`, hydration of lists and abstract types, `Context::command()`, `Router::listen()`. **Breaking (released by mistake as a minor):** shape of results. |
| 3.5.0 | 2026-12-29 | Daily log rotation (`LOG_RETENTION_DAYS`). The log file name changes. |
| 3.4.0 | 2026-12-29 | Webhook idempotency (`UpdateDeduplicator`), `HttpTransport`, `FakeTelegram`/`FakeTransport`. |
| 3.3.0 | 2026-12-29 | `FailureTracker` and redelivery cap, `FileRateLimiter`, typed responses (`resultAs()`), 5xx retries, `onChatMigrated()`/`onRecipientUnreachable()`, signature check, CI. |
| 3.2 | 2026-11-22 | Bot API 10.5.0 (**breaking** for positional calls: optional `chat_id`). |
| 3.1 | 2026-11-10 | Widgets, shared queries, TON features. |
| 3.0 | 2026-10-10 | Rewrite: synchronous with `curl_multi`, generated methods and types. Replaces 2.x. |

The 2.x series (amphp, Bot API 9.4–10.1) was a different framework sharing the package name.

## Security

### Supported versions

Security fixes go into the latest release of the current major version. Older versions are not patched: update to the latest release of the line you use or to the next major.

### Reporting a vulnerability

Please **do not open a public issue** for a security problem. Report it privately through GitHub: [Report a vulnerability](https://github.com/Bazzastyle/BazzaBot/security/advisories/new) (repository **Security** tab → **Report a vulnerability**). Include the version, what you can do with it, and the smallest example that shows it. This is a one-person project, so answers are best effort: a first reply within a few days, and a fix or a decision within weeks, depending on severity. A fix is published as a new release and credited to you if you wish.

### Scope

In scope: the code of this package (webhook request validation, secret token and IP checks, rate limiting, file handling, database access, token and secret handling in logs). Out of scope: bots built with the framework (their own handlers and configuration), Telegram itself, and the dependencies of the package, which should be reported to their own projects.

### Security checklist for your bots

- Always set `TELEGRAM_WEBHOOK_SECRET` (without it the webhook is not authenticated).
- Keep `.env` out of the webroot and out of version control; the `var/` folder must not be web-served.
- Protect `setup.php` with `SETUP_ACCESS_TOKEN` or delete it after use.
- Always use bound parameters (`[name, value, type]`) in queries: never concatenate user input into SQL.
- Check `$bot->admins->isAdmin()` before every privileged command.
- With `TELEGRAM_ALLOWED_IP_CHECK=true` pass `handleWebhook()` the **real** IP for your network topology.

## Design notes

- No `exit()`/network calls inside the database layer: errors always bubble up as `DatabaseException`.
- The default rate limiter (`RATE_LIMIT_STORAGE=memory`) keeps the buckets in process memory: correct for polling but not for webhook + PHP-FPM, where `RATE_LIMIT_STORAGE=file` is needed.
- The webhook IP allowlist is optional and disabled by default: the source IP must be passed explicitly by whoever integrates the framework, never read automatically from spoofable headers.
- The Telegram logger (`TelegramLogHandler`) uses a dedicated client connected only to the file logger, to prevent a prolonged Telegram outage from triggering a loop of failed notifications that log each other.
- No dependency-injection container, no event loop: `Bot` is just sugar over independent pieces.
- Generated code (`Types/`, `GeneratedMethods`, `TypeRegistry`) is never edited by hand; compatibility is guaranteed by snapshots and tests, not by hope.

## License

MIT: see the package's `LICENSE` file.
