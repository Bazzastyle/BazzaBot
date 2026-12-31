[← README](../README.md) · 🇮🇹 Italiano · [🇬🇧 English](en/testing.md)

# Test e qualità

## Testare gli handler senza rete

`Bazzastyle\BazzaBot\Testing\FakeTelegram` è un vero `TelegramClient` collegato a un transport finto: gli handler girano invariati, ma nulla esce dal processo. PHPUnit serve solo se lo usi nei tuoi test (le asserzioni sono di PHPUnit; senza PHPUnit lanciano `AssertionError`).

```php
use Bazzastyle\BazzaBot\Routing\{Context, Router};
use Bazzastyle\BazzaBot\Testing\FakeTelegram;

$telegram = FakeTelegram::create();
$telegram->reply('sendMessage', ['message_id' => 5, 'date' => 1, 'chat' => ['id' => 7, 'type' => 'private']]);

$router = (new Router())->command('start', function (Context $c): void {
    $c->client->sendMessage(chat_id: $c->update->getChatId(), text: 'Benvenuto');
});

$telegram->dispatch($router, [
    'update_id' => 1,
    'message' => ['message_id' => 1, 'date' => 1, 'chat' => ['id' => 7, 'type' => 'private'], 'text' => '/start'],
]);

$telegram->assertSent('sendMessage', ['chat_id' => 7, 'text' => 'Benvenuto'], times: 1);
```

| Metodo di `FakeTelegram` | Cosa fa |
|---|---|
| `FakeTelegram::create(int $maxRetries = 0, ?LoggerInterface $logger = null)` | crea l'istanza (retry disattivati di default, così i test non dormono; con `maxRetries: 1` li provi) |
| `reply($method, $result)` | accoda una risposta `ok` (senza risposte accodate ogni chiamata riesce con `true`) |
| `fail($method, $code, $description, $parameters)` | accoda un errore API (utente che ha bloccato il bot, 429, `migrate_to_chat_id`…) |
| `failNetwork($method)` | simula un errore di rete |
| `dispatch($router, $update)` | costruisce `Update` + `Context` e li passa al router (array o JSON) |
| `context($update)` | solo il `Context`, per testare un handler singolo o un middleware |
| `requests($method = null)` | tutte le chiamate registrate |
| `assertSent($method, $expected, times: …)` | confronta solo i parametri elencati, dopo un round trip JSON: un oggetto `Types\*` e il suo array equivalente sono la stessa cosa |
| `assertNothingSent($method = null)` | verifica che non sia partito nulla |

Per costruire un client con impostazioni tue, passa un `Testing\FakeTransport` (implementa `HttpTransport`) come ultimo parametro di `TelegramClient`.

## Eseguire i test del framework

```bash
composer install
composer test
```

`DocsParityTest` mantiene allineate la documentazione italiana e inglese: fallisce se aggiungi una sezione, tabella, voce di elenco, blocco di codice o link in una sola lingua. Non giudica la traduzione, controlla la struttura.

I test che richiedono un driver PDO non disponibile vengono saltati automaticamente (`markTestSkipped`).

## Qualità: analisi statica e copertura

```bash
composer analyse          # PHPStan livello 8 su src/ (esclusi i file generati)
composer test:coverage    # phpunit + build/clover.xml (serve xdebug in modalità coverage oppure pcov)
composer check-coverage   # fallisce se la copertura di righe è sotto la soglia
```

- Con xdebug: `XDEBUG_MODE=coverage composer test:coverage`. phpdbg **non** è più supportato da PHPUnit.
- Copertura attuale ≈ 97% delle righe di `src/` (esclusi `src/Types` e `GeneratedMethods.php`); la soglia in CI (`COVERAGE_MIN` in `.github/workflows/tests.yml`) è 95.
- `TelegramClient`, `CurlMultiPool` e `PollingRunner` sono testati contro un **finto server Telegram** (`tests/Support/FakeTelegramServer.php`, un processo PHP locale a eventi): nessun test tocca la rete reale. Simula errori API, 429 con `retry_after`, risposte malformate, timeout e ritardi, e permette di misurare la concorrenza di `callMany()`/`broadcast()`.
- `NamedArgumentsHygieneTest` fallisce se in `src/`, `examples/`, `tools/` o negli esempi del README compare una chiamata posizionale a un metodo generato.

## Integrazione continua

- `tests.yml`: a ogni push e pull request esegue il controllo delle firme e i test su PHP 8.2–8.5, con `pdo_sqlite` attivo (i test del database non vengono saltati) e fallendo su deprecazioni e warning.
- `regenerate-api.yml`: ogni lunedì (e on demand) rigenera metodi e Tipi dalla specifica, controlla le firme, esegue i test e apre una pull request. Se ci sono rotture o test falliti la PR è una **bozza** con il problema scritto nella descrizione, così non viene unita per distrazione. Le PR aperte con `GITHUB_TOKEN` non attivano gli altri workflow: imposta il secret `REGEN_TOKEN` (un personal access token) per far girare `Tests` anche sulla PR.
- `live.yml`: la suite *Live* ogni notte e on demand.
- `mutation.yml`: mutation testing ogni lunedì e on demand.
- `release.yml`: a ogni tag `X.Y.Z` pubblica la GitHub Release con le note prese da `CHANGELOG.en.md` e `CHANGELOG.md`.

## Mutation testing (Infection)

La copertura dice quali righe i test eseguono, non se le verificano. Infection modifica il codice in piccoli modi (inverte una condizione, elimina una chiamata) e controlla che almeno un test fallisca: un mutante sopravvissuto indica codice eseguito ma non davvero verificato.

```bash
# Infection richiede PHP 8.3+ (il framework supporta 8.2): usalo come tool, non come dipendenza Composer
XDEBUG_MODE=coverage infection --threads=4        # ≈ 20 minuti; configurazione in infection.json5
```

- Punteggio: **MSI ≈ 92%** su 1869 mutanti (`src/`, esclusi i file generati); era ≈ 85% alla prima misurazione. I sopravvissuti sono per lo più in `RateLimit/FileRateLimiter`, `Webhook/UpdateDeduplicator` e `Update/Update`, ma in gran parte equivalenti (confini di un secondo, permessi, `flock`/`fflush` resi ridondanti da `fclose`) o osservabili solo da un altro processo.
- Non gira sulle pull request (troppo lento): il workflow `mutation.yml` gira ogni lunedì e on demand, fallisce sotto la soglia di `infection.json5` (90%) e pubblica il punteggio sulla dashboard Stryker, che alimenta il badge del README. Richiede il secret `STRYKER_DASHBOARD_API_KEY`.

## Fixture e snapshot della forma dei risultati

`tests/Fixtures/telegram/` contiene risposte e update di Telegram nella loro forma reale (`updates/<nome>.json` per gli update, `responses/<metodo>[.<variante>].json` per le risposte dei metodi), con dati inventati. `HydrationSnapshotTest` li fa passare da `ObjectHydrator` e confronta la **forma** del risultato (classi, liste, ciò che resta array) con lo snapshot salvato in `tests/Fixtures/telegram/snapshots/`.

Serve a impedire che la forma di un valore restituito cambi per errore, come accadde a `ObjectHydrator` nella 3.6.0: `check-signatures` già protegge le firme dei metodi, ma non questo. Se il test fallisce e la modifica è voluta, la forma è cambiata per chi legge i risultati, quindi è una rottura (vedi [Versioni](../VERSIONING.md)): decidi la versione, scrivi la voce di CHANGELOG, poi rigenera con:

```bash
php tools/snapshot-hydration.php
```

Per aggiungere un caso, metti il JSON in `updates/` o `responses/` ed esegui lo stesso comando. Il repository non deve mai contenere dati di persone reali.

### Update reali (`real_*.json`)

I file `updates/real_*.json` sono update registrati da un bot di **test** e anonimizzati: contengono ciò che Telegram invia davvero, campi deprecati compresi. `RealPayloadsTest` fallisce quando Telegram invia un campo che i tipi non modellano e che non è uno dei deprecati noti (sostituiti da un campo moderno, ad esempio `forward_from` da `forward_origin`). Per aggiungerne altri:

```bash
# 1. messaggi su cui una persona può agire (risposta, pulsante, sondaggio) nella chat di test
TELEGRAM_TEST_TOKEN=... TELEGRAM_TEST_CHAT_ID=... php tools/capture-updates.php prepare
# 2. registra gli update per 5 minuti mentre agisci nella chat; la cartella deve stare FUORI dal repository
TELEGRAM_TEST_TOKEN=... php tools/capture-updates.php record /tmp/raw 300
# 3. sostituisce id, nomi, username, file id e link; fallisce se resta un valore originale
php tools/capture-updates.php sanitize /tmp/raw /tmp/clean
```

Leggi i file in `/tmp/clean`, copia quelli che ti servono in `tests/Fixtures/telegram/updates/real_<tipo>_<variante>.json` ed esegui `php tools/snapshot-hydration.php`. Il testo dei messaggi inoltrati viene mascherato, perché appartiene a qualcun altro. Usa solo un bot usa-e-getta senza webhook, mai un token di produzione.

## Test contro la vera API (suite Live)

`tests/Live/` esegue il framework contro il vero Telegram, con un bot di **test** e un gruppo di test: `getMe`, invio, modifica ed eliminazione di un messaggio, entità e inoltri idratati come oggetti, un errore API restituito e non lanciato, un upload di file, `callMany`, informazioni sulla chat. I messaggi inviati hanno un prefisso e vengono cancellati alla fine (circa otto per esecuzione).

```bash
TELEGRAM_TEST_TOKEN=<token del bot di test> TELEGRAM_TEST_CHAT_ID=<id del gruppo> vendor/bin/phpunit --testsuite Live
```

Senza le due variabili i test vengono saltati; `phpunit` semplice esegue solo la suite `Unit`. Il bot deve stare nel gruppo, preferibilmente come amministratore, per poter cancellare i propri messaggi. **Non usare mai un bot o una chat di produzione.** Il token non va mai scritto in un file del repository.
