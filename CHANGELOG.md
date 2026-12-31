🇮🇹 Italiano · [🇬🇧 English](CHANGELOG.en.md)

# Changelog

Formato basato su [Keep a Changelog](https://keepachangelog.com/it/1.1.0/); le versioni seguono la politica
descritta in [VERSIONING.md](VERSIONING.md). Ogni rottura di compatibilità è elencata sotto **Rotture**.

## [Non rilasciato]

## [4.4.0] - 2026-12-31

### Aggiunto
- Sito web della documentazione (`site/`, italiano e inglese) pubblicato su GitHub Pages dal workflow `pages.yml`, che prima controlla che `docs/` sia allineata ai testi del sito (`python3 site/to-docs.py`) e che i link interni siano validi. `site/` non è nel pacchetto distribuito da Composer.
- Documentazione dettagliata (italiano e inglese): nuove pagine `docs/installation.md`, `docs/configuration.md` e `docs/reference.md` (e le versioni in `docs/en/`), con tutte le variabili `.env`, la struttura consigliata del progetto, il riferimento delle classi e la checklist di sicurezza.

### Modificato
- Documentazione ampliata e corretta rispetto al codice: `routing.md` (ordine di risoluzione, tabella di `UpdateType`, oggetto `Update`, middleware), `webhook.md` (stati HTTP, `PollingRunner`), `api-and-types.md` (`TelegramResponse`, `InputFile`), `reliability.md` (`callMany()`, parametri del client, logging), `database.md` e `testing.md`. Chiarito che `APP_TIMEZONE` e `TELEGRAM_UPDATE_MODE` compaiono in `examples/.env.example` ma non sono lette dal framework, che con sqlite il percorso del file va in `DB_HOST` e che una validazione fallita del webhook risponde 401. Nessuna modifica al codice.

## [4.3.9] - 2026-12-30

### Corretto
- `CHANGELOG.md` e `CHANGELOG.en.md`: mancava il riferimento `[4.3.8]` in fondo, richiesto da `ChangelogTest`; la 4.3.8 usciva con la CI rossa. Il codice distribuito è identico a quello della 4.3.8.

## [4.3.8] - 2026-12-30

### Aggiunto
- Workflow `release.yml`: a ogni tag `X.Y.Z` pubblica la Release GitHub con le note prese da `CHANGELOG.md` e `CHANGELOG.en.md` (fallisce senza pubblicare nulla se manca la sezione della versione). Serve alle "Immutable releases", che proteggono solo le Release e non i tag semplici.

## [4.3.7] - 2026-12-30

### Aggiunto
- 42 test mirati ai mutanti sopravvissuti nel resto del codice: log e contesto del `WebhookHandler` (nuovo
  `WebhookHandlerLoggingTest`), `FakeTransport` (nuovo `FakeTransportTest`) e messaggi di `FakeTelegram`, tipi di
  binding e codici di errore di `Connection`, `ObjectHydrator`, `FileLogger`, `TokenBucket`, `TelegramRateLimiter`,
  `Env`, `AdminList`, `Router`, `Update`, `TelegramResponse` e `Bot`: MSI ≈ 88% → ≈ 92%.

### Modificato
- Soglia minima di Infection alzata da 85% a 90% (`infection.json5`).

## [4.3.6] - 2026-12-30

### Modificato
- Infection invia al dashboard di Stryker il report HTML completo (`logs.stryker.report`) invece del solo punteggio
  (`badge`): la pagina del report risultava vuota. Le due opzioni si escludono a vicenda.

## [4.3.5] - 2026-12-30

### Aggiunto
- Test mirati ai mutanti sopravvissuti in `UpdateDeduplicator`, `FileRateLimiter` e `FailureTracker` (persistenza di
  "done", contenuto dei file di stato, ritmo di ricarica dei bucket, penalità 429 senza `retry_after`, finestra di
  pulizia di un minuto, permessi delle cartelle): MSI ≈ 85% → ≈ 88%.

### Modificato
- Soglia minima di Infection alzata da 80% a 85% (`infection.json5`).

## [4.3.4] - 2026-12-30

### Modificato
- `.qlty/qlty.toml`: Qlty non analizza più il codice generato (`src/Types`, `GeneratedMethods.php`, `TypeRegistry.php`),
  le fixture e la documentazione, e tratta `tests/` come codice di test; il voto di manutenibilità riguarda così
  solo il codice scritto a mano. Il file è escluso dall'archivio di distribuzione.

## [4.3.3] - 2026-12-30

### Modificato
- Le azioni GitHub dei workflow sono bloccate su un commit SHA (con il tag in commento) invece che su un tag mobile.
  `.github/dependabot.yml` le tiene aggiornate insieme ai vincoli Composer, con 7 giorni di attesa su ogni nuova release.
- L'archivio di distribuzione (`composer require`) non contiene più test, strumenti e configurazione CI (`.gitattributes`).

### Aggiunto
- `SECURITY.md`: versioni supportate, come segnalare una vulnerabilità in privato e ambito (italiano e inglese).
- Mutation testing con Infection (`infection.json5`, workflow `mutation.yml` settimanale e a richiesta): primo punteggio
  MSI ≈ 85%, soglia minima 80%, punteggio pubblicato sulla dashboard di Stryker (secret `STRYKER_DASHBOARD_API_KEY`).
  Infection richiede PHP 8.3+, quindi è usato come tool e non come dipendenza Composer.
- Il job Coverage carica lo stesso report Clover anche su Qlty (`qltysh/qlty-action/coverage`, secret
  `QLTY_COVERAGE_TOKEN`), oltre che su Codecov. Un token mancante o un'interruzione di Qlty non fanno fallire la build.

## [4.3.2] - 2026-12-30

### Aggiunto
- Test per funzionalità documentate che non ne avevano: `Router::fallback()` e `onText()`, `Bot::runPolling()` (con
  arresto da SIGTERM/SIGINT) e il collegamento del log su Telegram, `Config::has()`, `Context::has()`,
  `UpdateDeduplicator::releasePending()`, `FakeTransport::reset()`, gli errori con parametri di `FakeTelegram`, i
  ripieghi di `Update` per i `callback_query` e il corpo vuoto del webhook (400). Copertura delle istruzioni dal 95,3% al 97,6%.

### Modificato
- La soglia minima di copertura in CI (`COVERAGE_MIN`) passa da 90 a 95.

## [4.3.1] - 2026-12-30

### Aggiunto
- `DocsParityTest`: confronta la documentazione italiana e inglese (README, CHANGELOG, VERSIONING e `docs/`) e fallisce se
  una sezione, una tabella, una voce di elenco, un blocco di codice o un link esiste in una sola lingua; per il codice
  ignora commenti e stringhe. Nessun cambio al codice del framework.

## [4.3.0] - 2026-12-30

### Aggiunto
- 38 update reali (`tests/Fixtures/telegram/updates/real_*.json`) registrati da un bot di test e anonimizzati, con i
  relativi snapshot, e `RealPayloadsTest`, che fallisce se Telegram manda un campo non modellato dai tipi (salvo i
  deprecati già noti). Strumento `tools/capture-updates.php` (`prepare`, `record`, `sanitize`) e `UpdateSanitizer`, che
  rimappa identità e identificatori e maschera il testo inoltrato. Nessun cambio al codice del framework.

## [4.2.0] - 2026-12-30

### Modificato
- `callMany()` e `broadcast()` rinviano ora anche gli errori di rete e i 429 (oltre ai 5xx), con lo stesso budget
  `maxRetries`: solo le richieste fallite, mai quelle riuscite o con un 4xx. Per i 429 si attende `retry_after` (il rate
  limiter per le richieste con una chat, il client per le altre). Una richiesta che fallisce ancora dopo l'ultimo giro è
  restituita come risposta fallita. Come per `call()`, un timeout che nasconde una richiesta già eseguita può causare un
  doppio invio; per non rinviare gli errori di rete in bulk si imposta `maxRetries` a 0. Il messaggio di log del retry è
  ora `Telegram request failed (bulk), retrying`.

## [4.1.0] - 2026-12-30

### Aggiunto
- Suite `Live` (`tests/Live/`): prova il framework contro il vero Telegram con un bot e un gruppo di prova (`getMe`, invio,
  modifica e cancellazione, entità, inoltro, errore API, upload, `callMany`, informazioni sulla chat). Non fa parte di
  `phpunit` senza argomenti (ora `defaultTestSuite="Unit"`); il workflow `live.yml` la esegue ogni notte e a mano, con i
  segreti `TELEGRAM_TEST_TOKEN` e `TELEGRAM_TEST_CHAT_ID`.

## [4.0.0] - 2026-12-30

### Rotture
- **`MaybeInaccessibleMessage` non resta più un array**: `CallbackQuery::$message`, `Message::$pinned_message` e
  `PollOptionAdded`/`PollOptionDeleted::$poll_message` sono ora un `Message` oppure, se `date` è `0`, un
  `InaccessibleMessage`. Il codice che li leggeva come array (`$callback->message['chat']`) va aggiornato
  (`$callback->message->chat`). Senza `date` il valore resta un array. Per la politica di
  [VERSIONING.md](VERSIONING.md) è un cambio di forma dei risultati, quindi richiede la versione maggiore.
  Chi legge gli update da `$update->raw` non è toccato.

### Aggiunto
- `tests/Fixtures/telegram/`: 24 update e 17 risposte di metodi di Telegram nella forma reale (dati inventati) e i relativi
  snapshot. `HydrationSnapshotTest` fa fallire la CI se la forma di ciò che `ObjectHydrator` restituisce cambia, e
  `tools/snapshot-hydration.php` rigenera gli snapshot dopo una decisione voluta (un cambio di forma è una rottura:
  `VERSIONING.md`). È il controllo che mancava quando la 3.6.0 cambiò la forma dei risultati.

## [3.8.0] - 2026-12-30

### Aggiunto
- README (italiano e inglese): indice in cima; un test controlla che i collegamenti corrispondano ai titoli.
- `docs/` (italiano) e `docs/en/` (inglese): la documentazione dettagliata, un file per tema (routing, webhook, API e tipi,
  affidabilità, database, test, note di design). Il testo è quello del vecchio README, spostato e non riscritto.
- Un test controlla che ogni collegamento relativo nei file Markdown punti a un file e a un titolo che esistono.

### Modificato
- Il README è ora una pagina breve (circa 120 righe: caratteristiche, installazione, guida rapida, tabella della
  documentazione); le sezioni dettagliate sono in `docs/`. I collegamenti ai vecchi titoli del README non puntano più
  alla pagina giusta.
- README: corretta l'affermazione che i metodi generati si chiamino con argomenti posizionali (vanno chiamati sempre con
  argomenti con nome, come dice `VERSIONING.md`) e tolti i riferimenti a bot interni del progetto.

## [3.7.2] - 2026-12-30

### Modificato
- `.env.example` spostato dalla radice a `examples/.env.example`, con commenti più completi. Le variabili sono le stesse:
  nessun cambio di comportamento. README e VERSIONING puntano al nuovo percorso.

## [3.7.1] - 2026-12-30

### Aggiunto
- `CHANGELOG.en.md` e `VERSIONING.en.md`: traduzioni inglesi; `README.en.md` ora punta a quelle. Vanno aggiornate insieme
  agli originali (un test controlla che le versioni elencate coincidano).

### Modificato
- Documentazione: la voce della 3.6.0 su `ObjectHydrator` ora è sotto **Rotture**, con la nota su come restare sulla 3.5.x;
  `VERSIONING.md` precisa che un cambio dei tipi restituiti a runtime è una rottura anche se le firme non cambiano.

## [3.7.0] - 2026-12-30

### Aggiunto
- `README.en.md`: traduzione inglese completa del README (con selettore di lingua in cima a entrambi) e badge di stato in
  testa (CI, Packagist, scaricamenti, PHP, copertura Codecov, PHPStan, licenza, rigenerazione API, ultimo commit, issue,
  stelle). CHANGELOG e VERSIONING restano solo in italiano.
- `LICENSE`: il testo della licenza MIT già dichiarata in `composer.json` (mancava il file, quindi GitHub mostrava
  "licenza non specificata").
- CI: il job Coverage carica il report su Codecov (segreto `CODECOV_TOKEN`; un upload fallito non rompe la build).

### Modificato
- `callMany()` e `broadcast()` rinviano le sole richieste che hanno ricevuto un 5xx (stesso budget `maxRetries`, attesa
  0,5 s × tentativo, disattivabile con `TELEGRAM_RETRY_SERVER_ERRORS=false`), come già faceva `call()`. Errori di rete e 429
  in bulk restano non rinviati. Con un 502/504 che nasconde un messaggio già consegnato, questo può causare un doppio invio.

## [3.6.1] - 2026-12-29

### Interno
- Rigenerazione automatica: `tools/discard-comment-only-changes.php` annulla i file la cui unica differenza sono commenti o
  spazi (la specifica Telegram ritocca spesso le descrizioni), così il workflow non apre più PR fatte solo di rumore.
- Corretto un test che dichiarava `callable $next` invece di `\Closure $next` nel middleware: falliva su PHP 8.2-8.4.

## [3.6.0] - 2026-12-29

### Aggiunto
- `TelegramResponse::value()`: il risultato di ogni metodo generato già tipizzato (`Message`, `list<ChatMember>`, `bool`,
  `int`, ...). I metodi generati documentano il tipo con `@return TelegramResponse<...>`: la firma nativa non cambia.
- `TelegramResponse::$method` (la risposta sa a quale metodo appartiene) e `TypeRegistry`, generato da
  `tools/generate-registry.php` (eseguito da `tools/generate-api.php`).
- Idratazione di liste (anche di liste) e di tipi astratti tramite il campo discriminante.
- `Context::command()`, `commandArguments()` e `commandPrefix()`: il comando che il `Router` instrada davvero, con i prefissi
  configurati (`COMMAND_PREFIXES`), disponibile ai middleware prima del routing. Prima c'era solo `Update::getCommand()`,
  che conosce soltanto `/comando`.
- `Router::listen()`: più ascoltatori per lo stesso tipo di update, tutti eseguiti in ordine prima del routing
  (`onUpdateType()` resta a un handler per tipo, l'ultimo vince).
- `TelegramClient::__call()` accetta argomenti con nome (`$client->nuovoMetodo(chat_id: $id)`): PHP li inoltra al
  `__call()` con le chiavi, a differenza di quanto scritto finora nella documentazione.

### Rotture
- **`ObjectHydrator` (e quindi `resultAs()`, `Update::getMessage()`/`getFrom()`/`getChat()`) ora tipizza anche liste e tipi
  astratti**: `$message->entities` è una lista di `MessageEntity` e non più di array, `$message->forward_origin` un
  `MessageOriginUser`/... e non più un array. Il codice che li leggeva come array (`$m->entities[0]['type']`) va
  aggiornato (`$m->entities[0]->type`). Valori astratti sconosciuti o senza discriminante restano array.
  *Nota aggiunta con la 3.7.1:* questa è una rottura e per la politica di [VERSIONING.md](VERSIONING.md) avrebbe richiesto
  la versione 4.0.0; è uscita per errore come minore. Chi non può adeguare il codice resta sulla serie precedente con
  `"bazzastyle/bazzabot": "~3.5.0"` (accetta 3.5.x, non la 3.6). Chi legge gli update da `$update->raw` non è toccato.

### Interno
- Copertura dei test salita al 95% delle righe di `src/` (soglia CI 90); nuovi test per `WebhookValidator`, `Connection`,
  `DriverDetector`, `InputFile`, `TelegramRateLimiter`, `LogSupport`, `UpdateType` e le eccezioni.

## [3.5.0] - 2026-12-29

### Aggiunto
- Rotazione giornaliera dei log: `LOG_RETENTION_DAYS` (default 7, 0 la disattiva) e parametro `retentionDays` di
  `FileLogger`. I file del giorno si chiamano `nome-AAAA-MM-GG.estensione`; quelli più vecchi vengono cancellati.

### Modificato
- **Cambia il nome del file di log** per chi usa `Bot::fromEnvFile()`: con `APP_LOG_PATH=var/bot.log` si scrive in
  `var/bot-AAAA-MM-GG.log`. Il vecchio `var/bot.log` resta dov'è e non viene più aggiornato né cancellato. Per
  mantenere il comportamento precedente: `LOG_RETENTION_DAYS=0`.

## [3.4.0] - 2026-12-29

### Aggiunto
- Idempotenza del webhook: `UpdateDeduplicator` ignora un `update_id` già gestito o in corso (`WEBHOOK_DEDUP_TTL`,
  default 21600 s, 0 disattiva).
- `HttpTransport` e `CurlTransport`: `TelegramClient` accetta un trasporto sostituibile (ultimo parametro opzionale,
  nessuna rottura; il parametro `$pool` resta valido).
- `Testing\FakeTelegram` e `Testing\FakeTransport`: test degli handler senza rete, con `reply()`, `fail()`,
  `failNetwork()`, `dispatch()`, `assertSent()`, `assertNothingSent()`.

### Modificato
- Con la deduplicazione attiva (default) un update ripetuto non esegue più gli handler: se un bot si affidava a
  riconsegne di un update già riuscito, imposta `WEBHOOK_DEDUP_TTL=0`.

## [3.3.0] - 2026-12-29

Solo aggiunte e correzioni, nessuna rottura della firma pubblica.

### Aggiunto
- `FailureTracker` e budget di riconsegne del webhook: un update che fa lanciare un'eccezione viene riconsegnato da
  Telegram al massimo `WEBHOOK_MAX_RETRIES` volte (default 3), poi è loggato come scartato e confermato con 200.
- Risposte tipizzate: `TelegramResponse::resultAs()` / `resultListAs()`, `ObjectHydrator`, `HydrationException`,
  `Update::getMessage()` / `getFrom()` / `getChat()`.
- `FileRateLimiter` (`RATE_LIMIT_STORAGE=file`): rate limit condiviso tra processi PHP-FPM, con `flock`.
- Gestione degli errori di Telegram: retry dei 5xx (`TELEGRAM_RETRY_SERVER_ERRORS`, default attivo),
  `TelegramClient::onChatMigrated()` e `onRecipientUnreachable()`, e `TelegramResponse::isServerError()`,
  `getMigrateToChatId()`, `isBotBlocked()`, `isChatUnavailable()`, `isRecipientUnreachable()`.
- Controllo di compatibilità delle firme dei metodi generati (`tools/check-signatures.php`, baseline in
  `tests/Fixtures/method-signatures.json`), eseguito anche da `tools/generate-api.php` e dai test.
- Integrazione continua (`.github/workflows`): test su PHP 8.2–8.5, PHPStan livello 8, copertura minima, rigenerazione
  settimanale delle API con pull request.
- Test di `TelegramClient`, `CurlMultiPool`, `PollingRunner`, `TelegramLogHandler` contro un server Telegram finto.
- Docblock completi (`@param`, `@return`, `@throws`) su tutte le funzioni scritte a mano e sui metodi generati.

### Modificato
- `Bot::handleWebhook()` e `WebhookHandler::handle()` restituiscono ora un `int` (codice HTTP da inviare) invece di
  `void`: i chiamanti che ignorano il valore non cambiano. **Cambia il comportamento**: dentro il budget di riconsegne
  un errore dell'handler risponde 500 (prima 200 o crash, a seconda del punto del fallimento); con
  `WEBHOOK_MAX_RETRIES=-1` si mantiene il comportamento "ogni errore risponde 500".
- `getUpdates` con `timeout`: il timeout cURL è ora almeno `timeout + 10` secondi.
- Gli esempi e il README usano argomenti con nome per i metodi generati.

### Corretto
- `TelegramLogHandler` chiamava `sendMessage` in modo posizionale: dalla Bot API 10.5.0 il testo riceveva il chat id e
  le notifiche di log non arrivavano.
- Un long poll inattivo poteva scadere per il timeout cURL di 30 secondi.
- `curl_close()` (deprecato in PHP 8.5) generava un `Deprecated` a ogni richiesta.
- Tipi imprecisi trovati da PHPStan in `Context`, `Update`, `Config`, `AdminList`.

## [3.2] - 2026-11-22

### Rotture
- Bot API 10.5.0: `chat_id` è diventato opzionale e `text` è il primo parametro di `sendMessage()`. Le chiamate
  **posizionali** a molti metodi generati cambiano significato: usare sempre argomenti con nome.

### Aggiunto
- Metodi e tipi della Bot API 10.5.0.

## [3.1] - 2026-11-10

### Aggiunto
- Supporto a widget, query condivise e funzionalità legate a TON.

## [3.0] - 2026-10-10 (tag `1.0` sul ramo `v2`)

Riscrittura del framework: sincrono con `curl_multi`, namespace `Bazzastyle\BazzaBot`, metodi e tipi generati dalle
Bot API, rate limiter, router con middleware, polling e webhook, database PDO. Sostituisce la serie 2.x.
Il tag di questa versione è rimasto `1.0`: da qui in poi i tag seguono la serie 3.

## Serie 2.x (framework precedente, namespace `BazzaBot`, basato su amphp)

| Versione | Data | Bot API |
|---|---|---|
| 2.7 | 2026-07-01 | 10.1 |
| 2.6 | 2026-05-08 | 10.0 |
| 2.5 | 2026-04-12 | 9.6 |
| 2.4 | 2026-03-01 | 9.5 |
| 2.3 | — | 9.4 |

Condivide con la serie 3 solo il nome del pacchetto: il codice è un altro. Chi dipende da `^2.x` non riceve mai
la 3.x.

[Non rilasciato]: https://github.com/Bazzastyle/BazzaBot/compare/4.4.0...HEAD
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
