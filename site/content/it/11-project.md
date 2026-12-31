# Versioni, sicurezza e design

## Politica di versionamento

Il pacchetto segue il [Semantic Versioning](https://semver.org/lang/it/): `MAJOR.MINOR.PATCH`. Dalla 3.3.0 i tag hanno **tre componenti** (`3.3.0`, non `3.3`).

### Cos'è l'API pubblica

Coperto dalla politica:

- le classi e i metodi pubblici di `Bot`, `TelegramClient`, `TelegramResponse`, `Router`, `Context`, `Update`, `UpdateType`, `Config`, il database, i rate limiter, i logger, le eccezioni e `InputFile`;
- le variabili d'ambiente documentate in `examples/.env.example`;
- le classi in `src/Types/` e i metodi generati, **chiamati con argomenti nominati**.

Non coperto: tutto ciò che è `private`, i file in `tools/` e `tests/`, il formato dei file di stato (`rate_limit_*.json`, `webhook_failures_*`) e il testo dei messaggi di log.

### Cosa fa salire quale numero

| Modifica | Versione |
|---|---|
| Correzione di un bug senza cambiare l'API | patch |
| Nuove funzionalità, nuovi parametri opzionali **in coda**, nuova versione della Bot API senza rimozioni | minor |
| Rimozione o rinomina di un metodo pubblico, un parametro che diventa obbligatorio, un tipo accettato più stretto, un tipo di ritorno diverso, un cambio di default che altera il comportamento in modo incompatibile | **major** |
| Nuova variabile d'ambiente con un default che mantiene il comportamento precedente | minor |

Un cambio di comportamento voluto (ad esempio i retry sui 5xx) va nel CHANGELOG sotto **Changed** e, quando può sorprendere, ha una variabile d'ambiente per tornare al comportamento precedente.

### I metodi generati seguono Telegram

I metodi di `GeneratedMethods` riflettono la specifica ufficiale e Telegram può cambiare l'ordine dei parametri (con la 10.5.0 `chat_id` è diventato opzionale e `text` è passato al primo posto). Per questo:

- **l'unico uso supportato è con argomenti nominati**: `sendMessage(chat_id: $id, text: 'ciao')`. Un test (`NamedArgumentsHygieneTest`) impedisce al codice e agli esempi del repository di fare altrimenti;
- cambiare l'ordine dei parametri o aggiungerne di nuovi **non è una rottura** per chi usa argomenti nominati e esce in una release minor; va comunque elencato nel CHANGELOG sotto **Breaking changes** quando rompe le chiamate posizionali;
- **rimuovere** un metodo, un parametro o un tipo di una Bot API è invece una rottura: se Telegram lo annuncia in anticipo il framework lo marca `@deprecated` in una minor e lo rimuove nella major successiva; se Telegram lo rimuove senza preavviso, la rimozione esce in una minor ma viene evidenziata nel CHANGELOG.

### Cosa il controllo delle firme non vede

Il controllo delle firme guarda i parametri e i tipi dichiarati, non ciò che un metodo restituisce a runtime. Un cambio della **forma dei valori restituiti** (ad esempio da array a oggetti tipizzati, come accadde a `ObjectHydrator` nella 3.6.0) è anch'esso una rottura per chi li legge e richiede la major. `HydrationSnapshotTest` (con `tools/snapshot-hydration.php`) protegge da questa seconda specie di rottura. Prima di rilasciare chiediti sempre: «il codice scritto per la versione precedente continua a funzionare senza modifiche?».

### Dipendere dal pacchetto

- Una serie si richiede con `"bazzastyle/bazzabot": "^4.0"` (accetta 4.x, mai 5); per restare sulla 3 usa `^3.8` (o `~3.5.0` per tornare prima della 3.6, vedi il CHANGELOG).
- La serie 2.x è un framework diverso (namespace `BazzaBot`, basato su amphp): `^2.7` non riceve mai la 3.x e viceversa.
- Il `composer.lock` del progetto che usa il pacchetto deve puntare alla stessa serie del codice che gira: se il lock dice 2.7 ma `vendor/` contiene la 3.x, un `composer install` pulito sostituisce il codice.

### Procedura di rilascio

1. Sposta le voci di `[Unreleased]` sotto la nuova versione, con data, e aggiorna i link in fondo al CHANGELOG.
2. Se ci sono rotture: versione major.
3. `composer test`, `composer analyse`, `php tools/check-signatures.php` verdi.
4. `php tools/snapshot-signatures.php` se la baseline cambia, e commit.
5. Tag annotato a tre componenti: `git tag -a 3.3.0 -m "3.3.0"` e `git push origin 3.3.0`. Il workflow `release.yml` pubblica la GitHub Release.

## Changelog: le tappe principali

Il changelog completo (formato [Keep a Changelog](https://keepachangelog.com/it/1.1.0/)) è in `CHANGELOG.md` / `CHANGELOG.en.md` nel pacchetto.

| Versione | Data | Novità principali |
|---|---|---|
| **4.3.9** | 2026-12-30 | Correzione del riferimento di link nel CHANGELOG richiesto da `ChangelogTest` (codice identico alla 4.3.8). |
| 4.3.8 | 2026-12-30 | Workflow `release.yml`: pubblica la GitHub Release con le note dal CHANGELOG. |
| 4.3.7 | 2026-12-30 | 42 test mirati ai mutanti sopravvissuti: MSI ≈ 88% → ≈ 92%; soglia Infection al 90%. |
| 4.3.3 | 2026-12-30 | GitHub Actions fissate a SHA; Dependabot; `SECURITY.md`; mutation testing con Infection. |
| 4.3.2 | 2026-12-30 | Test per funzionalità documentate che non ne avevano; copertura 95,3% → 97,6%. |
| 4.3.1 | 2026-12-30 | `DocsParityTest`: documentazione IT/EN allineata. |
| 4.3.0 | 2026-12-30 | 38 update reali anonimizzati come fixture e `RealPayloadsTest`. |
| 4.2.0 | 2026-12-30 | `callMany()`/`broadcast()` rinviano anche errori di rete e 429. |
| 4.1.0 | 2026-12-30 | Suite *Live* contro il vero Telegram. |
| **4.0.0** | 2026-12-30 | **Breaking:** `MaybeInaccessibleMessage` non resta più un array (`Message` o `InaccessibleMessage`). |
| 3.8.0 | 2026-12-30 | Documentazione dettagliata in `docs/` (IT) e `docs/en/` (EN). |
| 3.7.x | 2026-12-30 | README inglese, `LICENSE` MIT, `callMany()`/`broadcast()` riprovano i 5xx; `.env.example` spostato in `examples/`. |
| 3.6.0 | 2026-12-29 | `TelegramResponse::value()`, idratazione di liste e tipi astratti, `Context::command()`, `Router::listen()`. **Breaking (uscita per errore come minor):** forma dei risultati. |
| 3.5.0 | 2026-12-29 | Rotazione giornaliera dei log (`LOG_RETENTION_DAYS`). Cambia il nome del file di log. |
| 3.4.0 | 2026-12-29 | Idempotenza del webhook (`UpdateDeduplicator`), `HttpTransport`, `FakeTelegram`/`FakeTransport`. |
| 3.3.0 | 2026-12-29 | `FailureTracker` e limite alle riconsegne, `FileRateLimiter`, risposte tipizzate (`resultAs()`), retry dei 5xx, `onChatMigrated()`/`onRecipientUnreachable()`, controllo delle firme, CI. |
| 3.2 | 2026-11-22 | Bot API 10.5.0 (**breaking** per le chiamate posizionali: `chat_id` opzionale). |
| 3.1 | 2026-11-10 | Widget, query condivise, funzionalità TON. |
| 3.0 | 2026-10-10 | Riscrittura: sincrono con `curl_multi`, metodi e tipi generati. Sostituisce la 2.x. |

La serie 2.x (amphp, Bot API 9.4–10.1) era un framework diverso con lo stesso nome di pacchetto.

## Sicurezza

### Versioni supportate

Le correzioni di sicurezza entrano nell'ultima release della versione maggiore corrente. Le versioni precedenti non vengono corrette: aggiorna all'ultima release della linea che usi o alla major successiva.

### Segnalare una vulnerabilità

**Non aprire una issue pubblica** per un problema di sicurezza. Segnalalo in privato tramite GitHub: [Report a vulnerability](https://github.com/Bazzastyle/BazzaBot/security/advisories/new) (scheda **Security** del repository → **Report a vulnerability**). Indica la versione, cosa si riesce a fare e l'esempio più piccolo che lo mostra. È un progetto portato avanti da una persona: le risposte sono "best effort", una prima risposta in pochi giorni e una correzione o decisione in qualche settimana, secondo la gravità. La correzione esce come nuova release, con il tuo nome se lo desideri.

### Ambito

Rientrano: il codice di questo pacchetto (validazione delle richieste webhook, controlli di secret token e IP, rate limiting, gestione dei file, accesso al database, gestione di token e segreti nei log). Non rientrano: i bot costruiti con il framework (i loro handler e la loro configurazione), Telegram stesso e le dipendenze del pacchetto, da segnalare ai rispettivi progetti.

### Checklist di sicurezza per i tuoi bot

- Imposta sempre `TELEGRAM_WEBHOOK_SECRET` (senza, il webhook non è autenticato).
- Tieni `.env` fuori dal webroot e dal controllo di versione; la cartella `var/` non deve essere servita dal web.
- Proteggi `setup.php` con `SETUP_ACCESS_TOKEN` o cancellalo dopo l'uso.
- Usa sempre i parametri legati (`[nome, valore, tipo]`) nelle query: mai concatenare input utente nell'SQL.
- Verifica `$bot->admins->isAdmin()` prima di ogni comando privilegiato.
- Con `TELEGRAM_ALLOWED_IP_CHECK=true` passa a `handleWebhook()` l'IP **reale** secondo la tua topologia di rete.

## Scelte di design

- Nessun `exit()` né chiamata di rete nel livello database: gli errori risalgono sempre come `DatabaseException`.
- Il rate limiter di default (`RATE_LIMIT_STORAGE=memory`) tiene i bucket nella memoria del processo: corretto per il polling ma non per webhook + PHP-FPM, dove serve `RATE_LIMIT_STORAGE=file`.
- L'allowlist IP del webhook è opzionale e disattivata di default: l'IP sorgente va passato esplicitamente da chi integra il framework, mai letto in automatico da header falsificabili.
- Il logger Telegram (`TelegramLogHandler`) usa un client dedicato collegato solo al logger su file, per impedire che un blackout prolungato di Telegram scateni un ciclo di notifiche fallite che si loggano a vicenda.
- Nessun container di dependency injection, nessun event loop: `Bot` è solo zucchero sintattico su pezzi indipendenti.
- Il codice generato (`Types/`, `GeneratedMethods`, `TypeRegistry`) non si modifica a mano; la compatibilità è garantita da snapshot e test, non dalla speranza.

## Licenza

MIT: vedi il file `LICENSE` del pacchetto.
