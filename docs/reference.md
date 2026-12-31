[← README](../README.md) · 🇮🇹 Italiano · [🇬🇧 English](en/reference.md)

# Riferimento delle classi

Tutte le classi sono nel namespace radice `Bazzastyle\BazzaBot\` e sono `final` (salvo dove indicato). L'API pubblica coperta dal [versionamento](../VERSIONING.md) comprende `Bot`, `TelegramClient`, `TelegramResponse`, `Router`, `Context`, `Update`, `UpdateType`, `Config`, il database, i rate limiter, i logger, le eccezioni e `InputFile`.

## Mappa dei sorgenti

| Cartella | Contenuto |
|---|---|
| `src/Bot.php` | facciata `Bot` |
| `src/Auth/` | `AdminList` |
| `src/Config/` | `Config`, `Env` |
| `src/Database/` | `Connection`, `DriverDetector` |
| `src/Exception/` | gerarchia delle eccezioni |
| `src/Http/` | `TelegramClient`, `TelegramResponse`, `GeneratedMethods` (trait generato, 194 metodi), `InputFile`, `CurlMultiPool`, `CurlTransport`, `HttpTransport`, `ObjectHydrator`, `TypeRegistry` |
| `src/Log/` | `FileLogger`, `TelegramLogHandler`, `MultiLogger`, `LogSupport` |
| `src/Polling/` | `PollingRunner` |
| `src/RateLimit/` | `RateLimiterInterface`, `TelegramRateLimiter`, `FileRateLimiter`, `TokenBucket` |
| `src/Routing/` | `Router`, `Context`, `MiddlewareInterface` |
| `src/Testing/` | `FakeTelegram`, `FakeTransport` |
| `src/Types/` | 425 tra classi e interfacce generate (oggetti della Bot API) |
| `src/Update/` | `Update`, `UpdateType` |
| `src/Webhook/` | `WebhookHandler`, `WebhookValidator`, `FailureTracker`, `UpdateDeduplicator` |

## `Bot`

```php
Bot::fromEnvFile(string $envPath, ?string $tokenOverride = null): Bot
$bot->handleWebhook(?string $rawBody = null, ?string $secretHeader = null, ?string $sourceIp = null): int
$bot->runPolling(?string $offsetStoragePath = null): void
```

Proprietà `readonly`: `config` (`Config`), `logger` (`LoggerInterface`), `client` (`TelegramClient`), `router` (`Router`), `database` (`?Connection`), `admins` (`AdminList`).

## `Router`

```php
new Router(array $commandPrefixes = ['/'])
->command(string $name, callable $handler): static            // handler(Context, string $args)
->callback(string $exactData, callable $handler): static      // handler(Context)
->callbackPattern(string $pattern, callable $handler): static // fnmatch
->onUpdateType(UpdateType $type, callable $handler): static   // uno per tipo, l'ultimo vince
->listen(UpdateType $type, callable $listener): static        // più listener per tipo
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
// ->sendMessage(...), ->sendPhoto(...), ...  194 metodi generati, solo argomenti nominati
```

## Altri componenti

| Classe | Metodi pubblici principali |
|---|---|
| `Config\Config` | `fromEnvFile()`, `get()`, `has()`, `getString()`, `getInt()`, `getBool()`, `require()` |
| `Config\Env` | `load(path): array`, `putIntoEnvironment(array $vars, bool $overwriteExisting = false)` |
| `Auth\AdminList` | `__construct(array $ids)`, `fromConfig($config, $key = 'ADMINS')`, `isAdmin(int\|string\|null)`, `isEmpty()`, `all()` |
| `Database\Connection` | `fromConfig()`, `query()`, `execute()`, `insertAndGetId()`, `transaction()`, `pdo()` |
| `Http\InputFile` | `__construct($path, $fileName = null)`, `getPath()`, `getFileName()`, `toCurlFile()` |
| `Http\CurlMultiPool` | `execute(iterable $handleFactories): array` |
| `Polling\PollingRunner` | `__construct(client, router, logger, offsetStoragePath, limit = 100, timeout = 30, ?allowedUpdates = null)`, `run()`, `stop()` |
| `RateLimit\TelegramRateLimiter` | limiter in memoria: `acquire($chatId, $isGroup)`, `onResponse($chatId, $response)` |
| `RateLimit\FileRateLimiter` | stesso contratto, stato su file con `flock`; `reserve($chatId, $isGroup): float` |
| `RateLimit\TokenBucket` | `tryConsume()`, `waitTime()`, `waitAndConsume()` |
| `Log\FileLogger` | PSR-3; `__construct($filePath, $channel, $minLevel, $retentionDays = 0, ?$clock = null)`, `currentFilePath()` |
| `Log\TelegramLogHandler` | PSR-3; invia i log a una chat |
| `Log\MultiLogger` | PSR-3; inoltra a più logger |
| `Webhook\WebhookValidator` | `validateSecretToken(?string)`, `validateSourceIp(?string)` — lanciano `WebhookValidationException` |
| `Webhook\WebhookHandler` | `handle($rawBody, $secretHeader, $sourceIp): int` |
| `Webhook\FailureTracker` | `recordFailure(int $updateId): bool`, `failures()`, `clear()`, `getMaxRetries()` |
| `Webhook\UpdateDeduplicator` | `claim()`, `complete()`, `release()`, `releasePending()` |
| `Testing\FakeTelegram` | vedi [Test e qualità](testing.md) |

## Gerarchia delle eccezioni

Tutte estendono `Exception\BazzabotException` (che estende `\RuntimeException`).

| Eccezione | Quando |
|---|---|
| `ConfigException` | chiave `.env` mancante, driver PDO non disponibile, cartella non scrivibile, file inesistente in `InputFile` |
| `DatabaseException` | qualsiasi errore PDO (`fromPdoException()` conserva SQL e causa) |
| `TelegramApiException` | risposta non `ok` con `throwIfError()`/`value()`; `getResponse()`, `getMethod()`, `getParams()` |
| `HydrationException` | il risultato non ha la forma documentata nei tipi |
| `InvalidUpdateException` | update senza `update_id` o JSON non valido |
| `RateLimitExceededException` | 429 persistenti oltre il budget di retry; `getChatId()`, `getAttempts()` |
| `WebhookValidationException` | secret token o IP non validi |

## Rigenerazione e strumenti (`tools/`)

Gli script in `tools/` non fanno parte dell'API pubblica e non sono nel pacchetto distribuito da Composer (ma stanno nel repository).

| Script | Comando Composer | Scopo |
|---|---|---|
| `generate-api.php` | `composer generate-api` | rigenera Tipi, metodi e registro, poi controlla le firme |
| `generate-types.php` / `generate-methods.php` / `generate-registry.php` | — | i tre passi separati |
| `check-signatures.php` | `composer check-signatures` | confronta le firme con la baseline |
| `snapshot-signatures.php` | `composer snapshot-signatures` | registra la nuova baseline |
| `snapshot-hydration.php` | — | rigenera gli snapshot della forma dei risultati |
| `capture-updates.php` | — | registra e anonimizza update reali da un bot di test |
| `check-coverage.php` | `composer check-coverage` | soglia di copertura |
