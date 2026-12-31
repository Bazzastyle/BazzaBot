[🇮🇹 Italiano](CHANGELOG.md) · 🇬🇧 English

# Changelog

Format based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/); versions follow the policy
described in [VERSIONING.en.md](VERSIONING.en.md). Every compatibility break is listed under **Breaking changes**.

## [Unreleased]

## [4.4.0] - 2026-12-31

### Added
- Documentation website (`site/`, Italian and English) published to GitHub Pages by the `pages.yml` workflow, which first checks that `docs/` matches the site texts (`python3 site/to-docs.py`) and that internal links resolve. `site/` is not part of the package distributed by Composer.
- Detailed documentation (Italian and English): new pages `docs/installation.md`, `docs/configuration.md` and `docs/reference.md` (and the versions in `docs/en/`), with every `.env` variable, the suggested project layout, the class reference and the security checklist.

### Changed
- Documentation expanded and checked against the code: `routing.md` (resolution order, `UpdateType` table, the `Update` object, middleware), `webhook.md` (HTTP statuses, `PollingRunner`), `api-and-types.md` (`TelegramResponse`, `InputFile`), `reliability.md` (`callMany()`, client parameters, logging), `database.md` and `testing.md`. Clarified that `APP_TIMEZONE` and `TELEGRAM_UPDATE_MODE` appear in `examples/.env.example` but are not read by the framework, that with sqlite the file path goes in `DB_HOST`, and that a failed webhook validation answers 401. No code changes.

## [4.3.9] - 2026-12-30

### Fixed
- `CHANGELOG.md` and `CHANGELOG.en.md`: the `[4.3.8]` link reference at the bottom, required by `ChangelogTest`, was missing, so 4.3.8 shipped with a red CI. The distributed code is identical to 4.3.8.

## [4.3.8] - 2026-12-30

### Added
- `release.yml` workflow: on every `X.Y.Z` tag it publishes the GitHub Release with the notes taken from `CHANGELOG.en.md` and `CHANGELOG.md` (it fails without publishing anything if the version has no section). It exists for "Immutable releases", which protect Releases and not bare tags.

## [4.3.7] - 2026-12-30

### Added
- 42 tests aimed at the surviving mutants in the rest of the code: `WebhookHandler` logs and context (new
  `WebhookHandlerLoggingTest`), `FakeTransport` (new `FakeTransportTest`) and `FakeTelegram` messages, binding types
  and error codes of `Connection`, `ObjectHydrator`, `FileLogger`, `TokenBucket`, `TelegramRateLimiter`, `Env`,
  `AdminList`, `Router`, `Update`, `TelegramResponse` and `Bot`: MSI ≈ 88% → ≈ 92%.

### Changed
- Infection's minimum threshold raised from 85% to 90% (`infection.json5`).

## [4.3.6] - 2026-12-30

### Changed
- Infection sends the full HTML report to the Stryker dashboard (`logs.stryker.report`) instead of the score alone
  (`badge`): the report page was empty. The two options are mutually exclusive.

## [4.3.5] - 2026-12-30

### Added
- Tests aimed at the surviving mutants in `UpdateDeduplicator`, `FileRateLimiter` and `FailureTracker` (persistence of
  "done", content of the state files, bucket refill rate, 429 penalty without `retry_after`, the one-minute prune
  window, directory permissions): MSI ≈ 85% → ≈ 88%.

### Changed
- Infection's minimum threshold raised from 80% to 85% (`infection.json5`).

## [4.3.4] - 2026-12-30

### Changed
- `.qlty/qlty.toml`: Qlty no longer analyses the generated code (`src/Types`, `GeneratedMethods.php`, `TypeRegistry.php`),
  the fixtures and the documentation, and treats `tests/` as test code; the maintainability grade now covers only the
  hand-written code. The file is excluded from the distribution archive.

## [4.3.3] - 2026-12-30

### Changed
- The GitHub Actions in the workflows are pinned to a commit SHA (with the tag in a comment) instead of a moving tag.
  `.github/dependabot.yml` keeps them current together with the Composer constraints, waiting 7 days on every new release.
- The distribution archive (`composer require`) no longer holds tests, tools and CI configuration (`.gitattributes`).

### Added
- `SECURITY.md`: supported versions, how to report a vulnerability privately and the scope (English and Italian).
- Mutation testing with Infection (`infection.json5`, weekly and on-demand `mutation.yml` workflow): first score
  MSI ≈ 85%, minimum threshold 80%, score published to the Stryker dashboard (secret `STRYKER_DASHBOARD_API_KEY`).
  Infection needs PHP 8.3+, so it is used as a tool and not as a Composer dependency.
- The Coverage job uploads the same Clover report to Qlty as well (`qltysh/qlty-action/coverage`, secret
  `QLTY_COVERAGE_TOKEN`), besides Codecov. A missing token or a Qlty outage does not fail the build.

## [4.3.2] - 2026-12-30

### Added
- Tests for documented features that had none: `Router::fallback()` and `onText()`, `Bot::runPolling()` (stopped by
  SIGTERM/SIGINT) and the Telegram log wiring, `Config::has()`, `Context::has()`, `UpdateDeduplicator::releasePending()`,
  `FakeTransport::reset()`, `FakeTelegram` errors with parameters, the `Update` fallbacks for `callback_query` and the
  empty webhook body (400). Statement coverage from 95.3% to 97.6%.

### Changed
- The minimum coverage threshold in CI (`COVERAGE_MIN`) goes from 90 to 95.

## [4.3.1] - 2026-12-30

### Added
- `DocsParityTest`: compares the Italian and English documentation (README, CHANGELOG, VERSIONING and `docs/`) and fails
  when a section, table, list item, code block or link exists in one language only; for code it ignores comments and
  strings. No change to the framework code.

## [4.3.0] - 2026-12-30

### Added
- 38 real updates (`tests/Fixtures/telegram/updates/real_*.json`) recorded from a test bot and anonymised, with their
  snapshots, and `RealPayloadsTest`, which fails when Telegram sends a field the types do not model (except the known
  deprecated ones). The `tools/capture-updates.php` tool (`prepare`, `record`, `sanitize`) and `UpdateSanitizer`, which
  remaps identities and identifiers and masks forwarded text. No change to the framework code.

## [4.2.0] - 2026-12-30

### Changed
- `callMany()` and `broadcast()` now also resend network errors and 429s (besides 5xx), with the same `maxRetries` budget:
  only the failed requests, never those that succeeded or got a 4xx. For 429s the client waits for `retry_after` (the rate
  limiter for requests with a chat, the client for the others). A request still failing after the last round is returned
  as a failed response. As with `call()`, a timeout hiding a request that was in fact executed can cause a double send;
  to not resend network errors in bulk set `maxRetries` to 0. The retry log message is now
  `Telegram request failed (bulk), retrying`.

## [4.1.0] - 2026-12-30

### Added
- `Live` suite (`tests/Live/`): runs the framework against the real Telegram with a test bot and group (`getMe`, send,
  edit and delete, entities, forward, API error, upload, `callMany`, chat information). It is not part of plain `phpunit`
  (now `defaultTestSuite="Unit"`); the `live.yml` workflow runs it every night and on demand, with the secrets
  `TELEGRAM_TEST_TOKEN` and `TELEGRAM_TEST_CHAT_ID`.

## [4.0.0] - 2026-12-30

### Breaking changes
- **`MaybeInaccessibleMessage` no longer stays an array**: `CallbackQuery::$message`, `Message::$pinned_message` and
  `PollOptionAdded`/`PollOptionDeleted::$poll_message` are now a `Message` or, if `date` is `0`, an
  `InaccessibleMessage`. Code that read them as arrays (`$callback->message['chat']`) must be updated
  (`$callback->message->chat`). Without `date` the value stays an array. Under the policy in
  [VERSIONING.en.md](VERSIONING.en.md) this is a change in the shape of results, so it requires the major version.
  Code that reads updates from `$update->raw` is not affected.

### Added
- `tests/Fixtures/telegram/`: 24 updates and 17 method answers from Telegram in their real shape (invented data) and the
  matching snapshots. `HydrationSnapshotTest` fails CI when the shape of what `ObjectHydrator` returns changes, and
  `tools/snapshot-hydration.php` regenerates the snapshots after a deliberate decision (a shape change is a breaking
  change: `VERSIONING.en.md`). It is the check that was missing when 3.6.0 changed the shape of results.

## [3.8.0] - 2026-12-30

### Added
- README (Italian and English): table of contents at the top; a test checks that the links match the headings.
- `docs/` (Italian) and `docs/en/` (English): the detailed documentation, one file per topic (routing, webhook, API and
  types, reliability, database, testing, design notes). The text is that of the old README, moved and not rewritten.
- A test checks that every relative link in the Markdown files points to a file and a heading that exist.

### Changed
- The README is now a short page (about 120 lines: features, installation, quick start, documentation table); the
  detailed sections are in `docs/`. Links to the old README headings no longer land on the right page.
- README: fixed the claim that generated methods are called with positional arguments (they must always be called with
  named arguments, as `VERSIONING.en.md` says) and removed references to the project's internal bots.

## [3.7.2] - 2026-12-30

### Changed
- `.env.example` moved from the root to `examples/.env.example`, with fuller comments. The variables are the same:
  no change in behaviour. README and VERSIONING point to the new path.

## [3.7.1] - 2026-12-30

### Added
- `CHANGELOG.en.md` and `VERSIONING.en.md`: English translations; `README.en.md` now links to them. They must be updated
  together with the originals (a test checks that the listed versions match).

### Changed
- Documentation: the 3.6.0 entry about `ObjectHydrator` is now under **Breaking changes**, with the note on how to stay on 3.5.x;
  `VERSIONING.en.md` clarifies that a change in the types returned at runtime is a breaking change even when signatures do not change.

## [3.7.0] - 2026-12-30

### Added
- `README.en.md`: complete English translation of the README (with a language switcher at the top of both) and status
  badges at the top (CI, Packagist, downloads, PHP, Codecov coverage, PHPStan, license, API regeneration, last commit,
  issues, stars). CHANGELOG and VERSIONING remain Italian-only.
- `LICENSE`: the text of the MIT license already declared in `composer.json` (the file was missing, so GitHub showed
  "license not specified").
- CI: the Coverage job uploads the report to Codecov (`CODECOV_TOKEN` secret; a failed upload does not break the build).

### Changed
- `callMany()` and `broadcast()` resend only the requests that received a 5xx (same `maxRetries` budget, wait
  0.5 s × attempt, can be disabled with `TELEGRAM_RETRY_SERVER_ERRORS=false`), as `call()` already did. Network errors and 429
  in bulk are still not resent. With a 502/504 that hides an already delivered message, this can cause a double send.

## [3.6.1] - 2026-12-29

### Internal
- Automatic regeneration: `tools/discard-comment-only-changes.php` discards the files whose only difference is comments or
  whitespace (the Telegram specification often tweaks descriptions), so the workflow no longer opens PRs made only of noise.
- Fixed a test that declared `callable $next` instead of `\Closure $next` in the middleware: it failed on PHP 8.2-8.4.

## [3.6.0] - 2026-12-29

### Added
- `TelegramResponse::value()`: the result of every generated method, already typed (`Message`, `list<ChatMember>`, `bool`,
  `int`, ...). The generated methods document the type with `@return TelegramResponse<...>`: the native signature does not change.
- `TelegramResponse::$method` (the response knows which method it belongs to) and `TypeRegistry`, generated by
  `tools/generate-registry.php` (run by `tools/generate-api.php`).
- Hydration of lists (including lists of lists) and of abstract types through the discriminator field.
- `Context::command()`, `commandArguments()` and `commandPrefix()`: the command that the `Router` actually routes, with the configured
  prefixes (`COMMAND_PREFIXES`), available to middleware before routing. Previously there was only `Update::getCommand()`,
  which only knows `/command`.
- `Router::listen()`: multiple listeners for the same update type, all run in order before routing
  (`onUpdateType()` stays at one handler per type, the last one wins).
- `TelegramClient::__call()` accepts named arguments (`$client->newMethod(chat_id: $id)`): PHP forwards them to
  `__call()` with their keys, unlike what the documentation stated until now.

### Breaking changes
- **`ObjectHydrator` (and therefore `resultAs()`, `Update::getMessage()`/`getFrom()`/`getChat()`) now also types lists and abstract
  types**: `$message->entities` is a list of `MessageEntity` and no longer of arrays, `$message->forward_origin` is a
  `MessageOriginUser`/... and no longer an array. Code that read them as arrays (`$m->entities[0]['type']`) must be
  updated (`$m->entities[0]->type`). Unknown abstract values or ones without a discriminator remain arrays.
  *Note added with 3.7.1:* this is a breaking change and under the policy in [VERSIONING.en.md](VERSIONING.en.md) it would
  have required version 4.0.0; it was released as a minor by mistake. Anyone who cannot adapt their code stays on the previous
  series with `"bazzastyle/bazzabot": "~3.5.0"` (accepts 3.5.x, not 3.6). Code that reads updates from `$update->raw` is not affected.

### Internal
- Test coverage raised to 95% of the lines of `src/` (CI threshold 90); new tests for `WebhookValidator`, `Connection`,
  `DriverDetector`, `InputFile`, `TelegramRateLimiter`, `LogSupport`, `UpdateType` and the exceptions.

## [3.5.0] - 2026-12-29

### Added
- Daily log rotation: `LOG_RETENTION_DAYS` (default 7, 0 disables it) and `retentionDays` parameter of
  `FileLogger`. The day's files are named `name-YYYY-MM-DD.extension`; older ones are deleted.

### Changed
- **The log file name changes** for those using `Bot::fromEnvFile()`: with `APP_LOG_PATH=var/bot.log` it writes to
  `var/bot-YYYY-MM-DD.log`. The old `var/bot.log` stays where it is and is no longer updated or deleted. To
  keep the previous behavior: `LOG_RETENTION_DAYS=0`.

## [3.4.0] - 2026-12-29

### Added
- Webhook idempotency: `UpdateDeduplicator` ignores an `update_id` that was already handled or is in progress (`WEBHOOK_DEDUP_TTL`,
  default 21600 s, 0 disables it).
- `HttpTransport` and `CurlTransport`: `TelegramClient` accepts a replaceable transport (last optional parameter,
  no break; the `$pool` parameter remains valid).
- `Testing\FakeTelegram` and `Testing\FakeTransport`: handler tests without network, with `reply()`, `fail()`,
  `failNetwork()`, `dispatch()`, `assertSent()`, `assertNothingSent()`.

### Changed
- With deduplication active (default) a repeated update no longer runs the handlers: if a bot relied on
  redeliveries of an update that already succeeded, set `WEBHOOK_DEDUP_TTL=0`.

## [3.3.0] - 2026-12-29

Only additions and fixes, no break in the public signature.

### Added
- `FailureTracker` and webhook redelivery budget: an update that makes an exception be thrown is redelivered by
  Telegram at most `WEBHOOK_MAX_RETRIES` times (default 3), then it is logged as discarded and acknowledged with 200.
- Typed responses: `TelegramResponse::resultAs()` / `resultListAs()`, `ObjectHydrator`, `HydrationException`,
  `Update::getMessage()` / `getFrom()` / `getChat()`.
- `FileRateLimiter` (`RATE_LIMIT_STORAGE=file`): rate limit shared across PHP-FPM processes, with `flock`.
- Telegram error handling: retry of 5xx (`TELEGRAM_RETRY_SERVER_ERRORS`, default enabled),
  `TelegramClient::onChatMigrated()` and `onRecipientUnreachable()`, and `TelegramResponse::isServerError()`,
  `getMigrateToChatId()`, `isBotBlocked()`, `isChatUnavailable()`, `isRecipientUnreachable()`.
- Signature compatibility check for the generated methods (`tools/check-signatures.php`, baseline in
  `tests/Fixtures/method-signatures.json`), also run by `tools/generate-api.php` and by the tests.
- Continuous integration (`.github/workflows`): tests on PHP 8.2–8.5, PHPStan level 8, minimum coverage, weekly
  API regeneration with a pull request.
- Tests of `TelegramClient`, `CurlMultiPool`, `PollingRunner`, `TelegramLogHandler` against a fake Telegram server.
- Complete docblocks (`@param`, `@return`, `@throws`) on all hand-written functions and on the generated methods.

### Changed
- `Bot::handleWebhook()` and `WebhookHandler::handle()` now return an `int` (HTTP code to send) instead of
  `void`: callers that ignore the value are unaffected. **The behavior changes**: within the redelivery budget
  a handler error responds 500 (previously 200 or a crash, depending on where the failure occurred); with
  `WEBHOOK_MAX_RETRIES=-1` the "every error responds 500" behavior is kept.
- `getUpdates` with `timeout`: the cURL timeout is now at least `timeout + 10` seconds.
- The examples and the README use named arguments for the generated methods.

### Fixed
- `TelegramLogHandler` called `sendMessage` positionally: since Bot API 10.5.0 the text received the chat id and
  log notifications did not arrive.
- An idle long poll could expire because of the 30-second cURL timeout.
- `curl_close()` (deprecated in PHP 8.5) generated a `Deprecated` on every request.
- Imprecise types found by PHPStan in `Context`, `Update`, `Config`, `AdminList`.

## [3.2] - 2026-11-22

### Breaking changes
- Bot API 10.5.0: `chat_id` became optional and `text` is the first parameter of `sendMessage()`. **Positional** calls
  to many generated methods change meaning: always use named arguments.

### Added
- Methods and types of Bot API 10.5.0.

## [3.1] - 2026-11-10

### Added
- Support for widgets, shared queries and TON-related features.

## [3.0] - 2026-10-10 (tag `1.0` on the `v2` branch)

Rewrite of the framework: synchronous with `curl_multi`, namespace `Bazzastyle\BazzaBot`, methods and types generated from the
Bot APIs, rate limiter, router with middleware, polling and webhook, PDO database. Replaces the 2.x series.
The tag of this version remained `1.0`: from here on the tags follow the 3 series.

## 2.x series (previous framework, namespace `BazzaBot`, based on amphp)

| Version | Date | Bot API |
|---|---|---|
| 2.7 | 2026-07-01 | 10.1 |
| 2.6 | 2026-05-08 | 10.0 |
| 2.5 | 2026-04-12 | 9.6 |
| 2.4 | 2026-03-01 | 9.5 |
| 2.3 | — | 9.4 |

It shares only the package name with the 3 series: the code is different. Anyone depending on `^2.x` never receives
3.x.

[Unreleased]: https://github.com/Bazzastyle/BazzaBot/compare/4.4.0...HEAD
[4.4.0]: https://github.com/Bazzastyle/BazzaBot/compare/4.3.9...4.4.0
[4.3.9]: https://github.com/Bazzastyle/BazzaBot/compare/4.3.8...4.3.9
[4.3.8]: https://github.com/Bazzastyle/BazzaBot/compare/4.3.7...4.3.8
[4.3.7]: https://github.com/Bazzastyle/BazzaBot/compare/4.3.6...4.3.7
[4.3.6]: https://github.com/Bazzastyle/BazzaBot/compare/4.3.5...4.3.6
[4.3.5]: https://github.com/Bazzastyle/BazzaBot/compare/4.3.4...4.3.5
[4.3.4]: https://github.com/Bazzastyle/BazzaBot/compare/4.3.3...4.3.4
[4.3.3]: https://github.com/Bazzastyle/BazzaBot/compare/4.3.2...4.3.3
[4.3.2]: https://github.com/Bazzastyle/BazzaBot/compare/4.3.1...4.3.2
[4.3.1]: https://github.com/Bazzastyle/BazzaBot/compare/4.3.0...4.3.1
[4.3.0]: https://github.com/Bazzastyle/BazzaBot/compare/4.2.0...4.3.0
[4.2.0]: https://github.com/Bazzastyle/BazzaBot/compare/4.1.0...4.2.0
[4.1.0]: https://github.com/Bazzastyle/BazzaBot/compare/4.0.0...4.1.0
[4.0.0]: https://github.com/Bazzastyle/BazzaBot/compare/3.8.0...4.0.0
[3.8.0]: https://github.com/Bazzastyle/BazzaBot/compare/3.7.2...3.8.0
[3.7.2]: https://github.com/Bazzastyle/BazzaBot/compare/3.7.1...3.7.2
[3.7.1]: https://github.com/Bazzastyle/BazzaBot/compare/3.7.0...3.7.1
[3.7.0]: https://github.com/Bazzastyle/BazzaBot/compare/3.6.1...3.7.0
[3.6.1]: https://github.com/Bazzastyle/BazzaBot/compare/3.6.0...3.6.1
[3.6.0]: https://github.com/Bazzastyle/BazzaBot/compare/3.5.0...3.6.0
[3.5.0]: https://github.com/Bazzastyle/BazzaBot/compare/3.4.0...3.5.0
[3.4.0]: https://github.com/Bazzastyle/BazzaBot/compare/3.3.0...3.4.0
[3.3.0]: https://github.com/Bazzastyle/BazzaBot/compare/3.2...3.3.0
[3.2]: https://github.com/Bazzastyle/BazzaBot/compare/3.1...3.2
[3.1]: https://github.com/Bazzastyle/BazzaBot/compare/1.0...3.1
[3.0]: https://github.com/Bazzastyle/BazzaBot/tree/1.0
