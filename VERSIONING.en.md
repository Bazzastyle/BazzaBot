[🇮🇹 Italiano](VERSIONING.md) · 🇬🇧 English

# Versioning policy

The package follows [Semantic Versioning](https://semver.org/): `MAJOR.MINOR.PATCH`.
From 3.3.0 tags have **three components** (`3.3.0`, not `3.3`).

## What the public API is

Covered by the policy:

- the public classes and methods of `Bot`, `TelegramClient`, `TelegramResponse`, `Router`, `Context`, `Update`,
  `UpdateType`, `Config`, the database, the rate limiters, the loggers, the exceptions and `InputFile`;
- the environment variables documented in `examples/.env.example`;
- the classes in `src/Types/` and the generated methods, **called with named arguments** (see below).

Not covered: everything that is `private`, the files in `tools/` and `tests/`, the format of the state files
(`rate_limit_*.json`, `webhook_failures_*`) and the text of log messages.

## When to bump what

| Change | Version |
|---|---|
| Fixing a bug without changing the API | patch |
| New features, new optional parameters **at the end**, new Bot API version without removals | minor |
| Removal or rename of a public method, a parameter that becomes required, a narrowed accepted type, a different return type, a default change that alters behavior in an incompatible way | **major** |
| New environment variable with a default that keeps the previous behavior | minor |

An intentional behavior change (for example the 5xx retries) goes in the CHANGELOG under **Changed** and, when it can
surprise, has an environment variable to return to the previous behavior.

## Generated methods follow Telegram

The methods of `GeneratedMethods` reflect the official specification, and Telegram can change the order of the parameters
(with 10.5.0 `chat_id` became optional and `text` moved to first place). For this reason:

- **the only supported usage is with named arguments**: `sendMessage(chat_id: $id, text: 'ciao')`. A test
  (`NamedArgumentsHygieneTest`) prevents the repository's code and examples from doing otherwise;
- changing the order of the parameters or adding new ones **is not a break** for those using named arguments, and ships
  in a minor release; it must still be listed in the CHANGELOG under **Breaking changes** when it breaks positional calls;
- **removing** a method, a parameter or a type of a Bot API is instead a break: if Telegram announces it in advance,
  the framework marks it `@deprecated` in a minor release and removes it in the next major; if Telegram
  removes it without notice, the removal ships in a minor release but is highlighted in the CHANGELOG.

## What the signature check does not see

The signature check looks at declared parameters and types, not at what a method returns at runtime. A change in the
**shape of returned values** (for example from arrays to typed objects, as happened to `ObjectHydrator` in 3.6.0) is
also a breaking change for whoever reads them, and requires the major version. `HydrationSnapshotTest` (with `tools/snapshot-hydration.php`) guards this second kind of break, on the shape of what
`ObjectHydrator` builds from realistic payloads. Before releasing, always ask:
"does code written for the previous version keep working unchanged?".

## How it is checked

`php tools/check-signatures.php` (run by `tools/generate-api.php`, by the tests and by CI) compares the signatures of the
generated methods with the baseline `tests/Fixtures/method-signatures.json` and fails on every change that can break
a caller. Its purpose is to make the break **visible and deliberate**, not to forbid it: after deciding the version and
writing the CHANGELOG entry, the new baseline is recorded with `php tools/snapshot-signatures.php`.

## Release procedure

1. Move the entries of `[Unreleased]` under the new version, with a date, and update the links at the bottom of the CHANGELOG.
2. If there are breaks: major version (or, for positional calls of the generated methods only, see above).
3. `composer test`, `composer analyse`, `php tools/check-signatures.php` green.
4. `php tools/snapshot-signatures.php` if the baseline changes, and commit.
5. Three-component annotated tag: `git tag -a 3.3.0 -m "3.3.0"` and `git push origin 3.3.0`.

## Depending on the package

- A series is required with `"bazzastyle/bazzabot": "^4.0"` (accepts 4.x, never 5); to stay on 3 use `^3.8`
  (or `~3.5.0` to go back before 3.6, see the CHANGELOG).
- The 2.x series is a different framework (namespace `BazzaBot`): `^2.7` never receives 3.x and vice versa.
- The `composer.lock` of the project using the package must point to the same series as the code that runs: if the
  lock says 2.7 but `vendor/` contains 3.x, a clean `composer install` replaces the code.
