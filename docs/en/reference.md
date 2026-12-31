[← README](../../README.en.md) · [🇮🇹 Italiano](../reference.md) · 🇬🇧 English

# Class reference

All classes live in the root namespace `Bazzastyle\BazzaBot\` and are `final` (except where noted). The public API covered by the [versioning policy](../../VERSIONING.en.md) includes `Bot`, `TelegramClient`, `TelegramResponse`, `Router`, `Context`, `Update`, `UpdateType`, `Config`, the database, the rate limiters, the loggers, the exceptions and `InputFile`.

## Source map

| Folder | Contents |
|---|---|
| `src/Bot.php` | the `Bot` facade |
| `src/Auth/` | `AdminList` |
| `src/Config/` | `Config`, `Env` |
| `src/Database/` | `Connection`, `DriverDetector` |
| `src/Exception/` | exception hierarchy |
| `src/Http/` | `TelegramClient`, `TelegramResponse`, `GeneratedMethods` (generated trait, 194 methods), `InputFile`, `CurlMultiPool`, `CurlTransport`, `HttpTransport`, `ObjectHydrator`, `TypeRegistry` |
| `src/Log/` | `FileLogger`, `TelegramLogHandler`, `MultiLogger`, `LogSupport` |
| `src/Polling/` | `PollingRunner` |
| `src/RateLimit/` | `RateLimiterInterface`, `TelegramRateLimiter`, `FileRateLimiter`, `TokenBucket` |
| `src/Routing/` | `Router`, `Context`, `MiddlewareInterface` |
| `src/Testing/` | `FakeTelegram`, `FakeTransport` |
| `src/Types/` | 425 generated classes and interfaces (Bot API objects) |
| `src/Update/` | `Update`, `UpdateType` |
| `src/Webhook/` | `WebhookHandler`, `WebhookValidator`, `FailureTracker`, `UpdateDeduplicator` |

## `Bot`

```php
Bot::fromEnvFile(string $envPath, ?string $tokenOverride = null): Bot
$bot->handleWebhook(?string $rawBody = null, ?string $secretHeader = null, ?string $sourceIp = null): int
$bot->runPolling(?string $offsetStoragePath = null): void
```

`readonly` properties: `config` (`Config`), `logger` (`LoggerInterface`), `client` (`TelegramClient`), `router` (`Router`), `database` (`?Connection`), `admins` (`AdminList`).

## `Router`

```php
new Router(array $commandPrefixes = ['/'])
->command(string $name, callable $handler): static            // handler(Context, string $args)
->callback(string $exactData, callable $handler): static      // handler(Context)
->callbackPattern(string $pattern, callable $handler): static // fnmatch
->onUpdateType(UpdateType $type, callable $handler): static   // one per type, last wins
->listen(UpdateType $type, callable $listener): static        // several listeners per type
->onText(callable $handler): static
->fallback(callable $handler): static
->middleware(MiddlewareInterface $middleware): static
->dispatch(Context $context): void
```

## `Context`

```php
new Context(Update $update, TelegramClient $client, LoggerInterface $logger)
$context->update; $context->client; $context->logger        // readonly
->command(): ?string      ->commandArguments(): ?string      ->commandPrefix(): ?string
->set(string $key, mixed $value): void   ->get(string $key, mixed $default = null): mixed   ->has(string $key): bool
->stopPropagation(): void                ->isPropagationStopped(): bool
```

## `TelegramClient`

```php
new TelegramClient(
    string $token, RateLimiterInterface $rateLimiter, ?LoggerInterface $logger = null,
    string $apiEndpoint = 'https://api.telegram.org/bot', int $timeoutSeconds = 30,
    int $connectTimeoutSeconds = 10, int $maxRetries = 2, CurlMultiPool $pool = new CurlMultiPool(),
    bool $retryServerErrors = true, ?HttpTransport $transport = null,
)
->call(string $method, array $params = []): TelegramResponse
->callMany(array $requests): array                                // ['id' => ['method' => ..., 'params' => [...]]]
->broadcast(string $method, array $chatIds, array $paramsTemplate = []): iterable
->onChatMigrated(?\Closure $listener): void                       // fn(int|string $old, int $new)
->onRecipientUnreachable(?\Closure $listener): void               // fn(int|string $chatId, TelegramResponse $r)
// ->sendMessage(...), ->sendPhoto(...), ...  194 generated methods, named arguments only
```

## Other components

| Class | Main public methods |
|---|---|
| `Config\Config` | `fromEnvFile()`, `get()`, `has()`, `getString()`, `getInt()`, `getBool()`, `require()` |
| `Config\Env` | `load(path): array`, `putIntoEnvironment(array $vars, bool $overwriteExisting = false)` |
| `Auth\AdminList` | `__construct(array $ids)`, `fromConfig($config, $key = 'ADMINS')`, `isAdmin(int\|string\|null)`, `isEmpty()`, `all()` |
| `Database\Connection` | `fromConfig()`, `query()`, `execute()`, `insertAndGetId()`, `transaction()`, `pdo()` |
| `Http\InputFile` | `__construct($path, $fileName = null)`, `getPath()`, `getFileName()`, `toCurlFile()` |
| `Http\CurlMultiPool` | `execute(iterable $handleFactories): array` |
| `Polling\PollingRunner` | `__construct(client, router, logger, offsetStoragePath, limit = 100, timeout = 30, ?allowedUpdates = null)`, `run()`, `stop()` |
| `RateLimit\TelegramRateLimiter` | in-memory limiter: `acquire($chatId, $isGroup)`, `onResponse($chatId, $response)` |
| `RateLimit\FileRateLimiter` | same contract, state in a file with `flock`; `reserve($chatId, $isGroup): float` |
| `RateLimit\TokenBucket` | `tryConsume()`, `waitTime()`, `waitAndConsume()` |
| `Log\FileLogger` | PSR-3; `__construct($filePath, $channel, $minLevel, $retentionDays = 0, ?$clock = null)`, `currentFilePath()` |
| `Log\TelegramLogHandler` | PSR-3; sends logs to a chat |
| `Log\MultiLogger` | PSR-3; forwards to several loggers |
| `Webhook\WebhookValidator` | `validateSecretToken(?string)`, `validateSourceIp(?string)` — throw `WebhookValidationException` |
| `Webhook\WebhookHandler` | `handle($rawBody, $secretHeader, $sourceIp): int` |
| `Webhook\FailureTracker` | `recordFailure(int $updateId): bool`, `failures()`, `clear()`, `getMaxRetries()` |
| `Webhook\UpdateDeduplicator` | `claim()`, `complete()`, `release()`, `releasePending()` |
| `Testing\FakeTelegram` | see [Testing and quality](testing.md) |

## Exception hierarchy

All extend `Exception\BazzabotException` (which extends `\RuntimeException`).

| Exception | When |
|---|---|
| `ConfigException` | missing `.env` key, PDO driver unavailable, non-writable folder, missing file in `InputFile` |
| `DatabaseException` | any PDO error (`fromPdoException()` keeps the SQL and the cause) |
| `TelegramApiException` | non-`ok` response with `throwIfError()`/`value()`; `getResponse()`, `getMethod()`, `getParams()` |
| `HydrationException` | the result does not have the shape documented by the types |
| `InvalidUpdateException` | update without `update_id`, or invalid JSON |
| `RateLimitExceededException` | persistent 429s beyond the retry budget; `getChatId()`, `getAttempts()` |
| `WebhookValidationException` | invalid secret token or IP |

## Regeneration and tooling (`tools/`)

The scripts in `tools/` are not part of the public API and are not in the package distributed by Composer (they are in the repository).

| Script | Composer command | Purpose |
|---|---|---|
| `generate-api.php` | `composer generate-api` | regenerates Types, methods and registry, then checks the signatures |
| `generate-types.php` / `generate-methods.php` / `generate-registry.php` | — | the three separate steps |
| `check-signatures.php` | `composer check-signatures` | compares signatures with the baseline |
| `snapshot-signatures.php` | `composer snapshot-signatures` | records the new baseline |
| `snapshot-hydration.php` | — | regenerates the result-shape snapshots |
| `capture-updates.php` | — | records and anonymises real updates from a test bot |
| `check-coverage.php` | `composer check-coverage` | coverage threshold |
