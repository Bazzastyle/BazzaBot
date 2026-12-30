[← README](../../README.en.md) · [🇮🇹 Italiano](../testing.md) · 🇬🇧 English

# Testing and quality

## Continuous integration

- `.github/workflows/tests.yml`: on every push and pull request it runs the signature check and tests on PHP 8.2–8.5, with
  `pdo_sqlite` enabled (database tests are not skipped) and failing on deprecations and warnings.
- `.github/workflows/regenerate-api.yml`: every Monday (and on demand) it regenerates methods and Types from the spec, checks the
  signatures, runs the tests and opens a pull request. If there are breaks or failed tests the PR is a **draft** with the problem
  written in the description, so it is not merged by distraction. PRs opened with `GITHUB_TOKEN` do not trigger the other
  workflows: set the `REGEN_TOKEN` secret (a personal access token) to have `Tests` run on the PR as well.

## Testing your handlers without a network

`Bazzastyle\BazzaBot\Testing\FakeTelegram` is a real `TelegramClient` connected to a fake transport: the handlers run
unchanged, but nothing leaves the process. PHPUnit is needed only if you use it in your tests (the assertions are PHPUnit's;
without PHPUnit they throw `AssertionError`).

```php
use Bazzastyle\BazzaBot\Testing\FakeTelegram;

$telegram = FakeTelegram::create();
$telegram->reply('sendMessage', ['message_id' => 5, 'date' => 1, 'chat' => ['id' => 7, 'type' => 'private']]);

$router = (new Router())->command('start', function (Context $c): void {
    $c->client->sendMessage(chat_id: $c->update->getChatId(), text: 'Welcome');
});

$telegram->dispatch($router, [
    'update_id' => 1,
    'message' => ['message_id' => 1, 'date' => 1, 'chat' => ['id' => 7, 'type' => 'private'], 'text' => '/start'],
]);

$telegram->assertSent('sendMessage', ['chat_id' => 7, 'text' => 'Welcome'], times: 1);
```

- `reply($method, $result)` and `fail($method, $code, $description, $parameters)` queue responses (user who
  blocked the bot, 429, `migrate_to_chat_id`...); `failNetwork($method)` simulates a network error. With no responses queued
  every call succeeds with `true`.
- `assertSent()` compares only the listed parameters, after a JSON round trip: a `Types\*` object and its equivalent
  array are the same thing. `requests()` returns all the recorded calls.
- Retries are disabled by default (`create(maxRetries: 1)` to try them), so the tests do not sleep.
- To build a client with your own settings, pass a `Testing\FakeTransport` (implements `HttpTransport`) as the
  last parameter of `TelegramClient`.

## Tests

```bash
composer install
composer test
```

`DocsParityTest` keeps the Italian and English documentation aligned: it fails if you add a section, table, list item,
code block or link in one language only. It does not judge the translation, it checks the structure.

Tests that require an unavailable PDO driver are skipped automatically
(`markTestSkipped`); the "driver not available" test is instead skipped when the driver is
present (it verifies the opposite path).

## Quality: static analysis and coverage

```bash
composer analyse          # PHPStan livello 8 su src/ (esclusi i file generati)
composer test:coverage    # phpunit + build/clover.xml (needs xdebug in coverage mode or pcov)
composer check-coverage   # fails if line coverage is below the threshold
```

- With xdebug: `XDEBUG_MODE=coverage composer test:coverage`. phpdbg is **no longer** supported by PHPUnit.
- Current coverage ≈ 97% of the lines of `src/` (excluding `src/Types` and `GeneratedMethods.php`); the CI threshold
  (`COVERAGE_MIN` in `.github/workflows/tests.yml`) is 95 and should be raised over time.
- `TelegramClient`, `CurlMultiPool` and `PollingRunner` are tested against a **fake Telegram server**
  (`tests/Support/FakeTelegramServer.php`, a local event-driven PHP process): no test touches the real network.
  It simulates API errors, 429s with `retry_after`, malformed responses, timeouts and delays, and makes it possible to measure the
  concurrency of `callMany()`/`broadcast()`.
- `NamedArgumentsHygieneTest` fails if a positional call to a generated method appears in `src/`, `examples/`, `tools/` or in the README examples
  (the signature follows the Telegram schema and its order can change).

## Mutation testing (Infection)

Coverage says which lines the tests execute, not whether they verify them. Infection changes the code in small ways
(flips a condition, drops a call) and checks that at least one test fails: a surviving mutant points at code that is
run but not really verified.

```bash
# Infection needs PHP 8.3+ (the framework supports 8.2): use it as a tool, not as a Composer dependency
XDEBUG_MODE=coverage infection --threads=4        # ≈ 20 minutes; configuration in infection.json5
```

- Score: **MSI ≈ 88%** over 1869 mutants (src/, generated files excluded); it was ≈ 85% at the first measurement. The
  survivors are still mostly in `Webhook/UpdateDeduplicator`, `RateLimit/FileRateLimiter` and
  `Webhook/FailureTracker`, but are largely equivalent (one-second time boundaries, permissions, `flock`/`fflush` that
  `fclose` makes redundant) or only observable from another process, which Infection does not mutate.
- It does not run on pull requests (too slow): the `mutation.yml` workflow runs every Monday and on demand, fails
  below the threshold in `infection.json5` (85%) and publishes the score to the Stryker dashboard, which feeds the
  README badge. It needs the `STRYKER_DASHBOARD_API_KEY` secret.

## Fixtures and snapshots of the result shape

`tests/Fixtures/telegram/` holds Telegram responses and updates in their real shape (`updates/<name>.json` for updates,
`responses/<method>[.<variant>].json` for method answers), with invented data. `HydrationSnapshotTest` runs them through
`ObjectHydrator` and compares the **shape** of the result (classes, lists, what stays an array) with the snapshot saved in
`tests/Fixtures/telegram/snapshots/`.

It exists to stop the shape of a returned value from changing by accident, as happened with `ObjectHydrator` in 3.6.0:
`check-signatures` already guards method signatures, but not this. If the test fails and the change is intended, the shape
changed for whoever reads the results, which makes it a breaking change (see [VERSIONING.en.md](../../VERSIONING.en.md)): decide
the version, write the CHANGELOG entry, then regenerate with:

```bash
php tools/snapshot-hydration.php
```

To add a case, put the JSON in `updates/` or `responses/` and run the same command. The repository must never
hold real people's data.

### Real updates (`real_*.json`)

The `updates/real_*.json` files are updates recorded from a **test** bot and anonymised; they hold what Telegram really
sends, deprecated fields included. `RealPayloadsTest` fails when Telegram sends a field the types do not model and that
is not one of the known deprecated ones (replaced by a modern field, for example `forward_from` by `forward_origin`).
To add more:

```bash
# 1. messages a person can act on (reply, button, poll) in the test chat
TELEGRAM_TEST_TOKEN=... TELEGRAM_TEST_CHAT_ID=... php tools/capture-updates.php prepare
# 2. record updates for 5 minutes while you act in the chat; the folder must be OUTSIDE the repository
TELEGRAM_TEST_TOKEN=... php tools/capture-updates.php record /tmp/raw 300
# 3. replaces ids, names, usernames, file ids and links; fails if an original value is left
php tools/capture-updates.php sanitize /tmp/raw /tmp/clean
```

Read the files in `/tmp/clean`, copy the ones you need to `tests/Fixtures/telegram/updates/real_<type>_<variant>.json`
and run `php tools/snapshot-hydration.php`. The text of forwarded messages is masked, because it belongs to somebody
else; what was written in the test chat stays. Use a throw-away bot with no webhook only, never a production token.

## Tests against the real API (Live suite)

`tests/Live/` runs the framework against the real Telegram, with a **test** bot and a test group: `getMe`, sending,
editing and deleting a message, entities and forwards hydrated as objects, an API error returned and not thrown, a file
upload, `callMany`, chat information. The messages it sends carry a prefix and are deleted at the end (about eight per run).

```bash
TELEGRAM_TEST_TOKEN=<test bot token> TELEGRAM_TEST_CHAT_ID=<group id> vendor/bin/phpunit --testsuite Live
```

Without the two variables the tests are skipped; plain `phpunit` runs only the `Unit` suite. The bot must be in the
group, preferably as an administrator, so it can delete its own messages. **Never use a production bot or chat.** On GitHub
the `live.yml` workflow runs it every night and on demand, with the secrets `TELEGRAM_TEST_TOKEN` and
`TELEGRAM_TEST_CHAT_ID`; the token must never be written in a file of the repository.
