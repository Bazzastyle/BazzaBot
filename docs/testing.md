[← README](../README.md) · 🇮🇹 Italiano · [🇬🇧 English](en/testing.md)

# Test e qualità

## Integrazione continua

- `.github/workflows/tests.yml`: a ogni push e pull request esegue controllo firme e test su PHP 8.2–8.5, con
  `pdo_sqlite` attivo (i test del database non vengono saltati) e fallendo su deprecazioni e warning.
- `.github/workflows/regenerate-api.yml`: ogni lunedì (e a richiesta) rigenera metodi e Types dalla spec, controlla le
  firme, esegue i test e apre una pull request. Se ci sono rotture o test falliti la PR è una **bozza** con il problema
  scritto nella descrizione, così non si unisce per distrazione. Le PR aperte con `GITHUB_TOKEN` non avviano gli altri
  workflow: imposta il secret `REGEN_TOKEN` (un personal access token) per far girare `Tests` anche sulla PR.

## Testare i propri handler senza rete

`Bazzastyle\BazzaBot\Testing\FakeTelegram` è un `TelegramClient` vero collegato a un trasporto finto: gli handler girano
invariati, ma nulla esce dal processo. Serve PHPUnit solo se lo usi nei tuoi test (le asserzioni sono quelle di PHPUnit;
senza PHPUnit lanciano `AssertionError`).

```php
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

- `reply($method, $result)` e `fail($method, $codice, $descrizione, $parametri)` accodano le risposte (utente che ha
  bloccato il bot, 429, `migrate_to_chat_id`...); `failNetwork($method)` simula un errore di rete. Senza risposte in coda
  ogni chiamata riesce con `true`.
- `assertSent()` confronta solo i parametri elencati, dopo un round trip JSON: un oggetto `Types\*` e il suo array
  equivalente sono la stessa cosa. `requests()` restituisce tutte le chiamate registrate.
- I retry sono disattivati di default (`create(maxRetries: 1)` per provarli), così i test non dormono.
- Per costruire un client con impostazioni proprie, passa un `Testing\FakeTransport` (implementa `HttpTransport`) come
  ultimo parametro di `TelegramClient`.

## Test

```bash
composer install
composer test
```

`DocsParityTest` tiene allineate la documentazione italiana e quella inglese: se aggiungi una sezione, una tabella, una
voce di elenco, un blocco di codice o un link in una lingua sola, fallisce. Non giudica la traduzione, controlla la struttura.

I test che richiedono un driver PDO non disponibile vengono saltati automaticamente
(`markTestSkipped`); il test "driver non disponibile" viene invece saltato quando il driver è
presente (verifica il path opposto).

## Qualità: analisi statica e copertura

```bash
composer analyse          # PHPStan livello 8 su src/ (esclusi i file generati)
composer test:coverage    # phpunit + build/clover.xml (serve xdebug in modalità coverage oppure pcov)
composer check-coverage   # fallisce se la copertura delle righe è sotto la soglia
```

- Con xdebug: `XDEBUG_MODE=coverage composer test:coverage`. phpdbg **non** è più supportato da PHPUnit.
- Copertura attuale ≈ 97% delle righe di `src/` (esclusi `src/Types` e `GeneratedMethods.php`); la soglia in CI
  (`COVERAGE_MIN` in `.github/workflows/tests.yml`) è 95 e va alzata man mano.
- `TelegramClient`, `CurlMultiPool` e `PollingRunner` sono testati contro un **server Telegram finto**
  (`tests/Support/FakeTelegramServer.php`, un processo PHP locale a eventi): nessun test tocca la rete reale.
  Simula errori API, 429 con `retry_after`, risposte malformate, timeout e ritardi, e permette di misurare la
  concorrenza di `callMany()`/`broadcast()`.
- `NamedArgumentsHygieneTest` fallisce se in `src/`, `examples/`, `tools/` o negli esempi del README compare una
  chiamata posizionale a un metodo generato (la firma segue lo schema Telegram e può cambiare ordine).

## Mutation testing (Infection)

La copertura dice quali righe i test eseguono, non se le verificano. Infection modifica il codice in piccoli modi
(inverte una condizione, toglie una chiamata) e controlla che almeno un test fallisca: un mutante che sopravvive
indica codice eseguito ma non verificato davvero.

```bash
# Infection richiede PHP 8.3+ (il framework supporta 8.2): si usa come tool, non come dipendenza Composer
XDEBUG_MODE=coverage infection --threads=4        # ≈ 20 minuti; configurazione in infection.json5
```

- Punteggio: **MSI ≈ 88%** su 1869 mutanti (src/, esclusi i file generati); era ≈ 85% alla prima misura. I
  sopravvissuti restano soprattutto in `Webhook/UpdateDeduplicator`, `RateLimit/FileRateLimiter` e
  `Webhook/FailureTracker`, ma sono in gran parte equivalenti (confini di tempo di un secondo, permessi, `flock`/`fflush`
  che `fclose` rende superflui) o verificabili solo da un altro processo, che Infection non muta.
- Non gira sulle pull request (troppo lento): il workflow `mutation.yml` parte ogni lunedì e a richiesta, rifiuta
  punteggi sotto la soglia di `infection.json5` (85%) e pubblica il punteggio sulla dashboard di Stryker, che
  alimenta il badge del README. Serve il secret `STRYKER_DASHBOARD_API_KEY`.

## Fixture e snapshot della forma dei risultati

`tests/Fixtures/telegram/` contiene risposte e update di Telegram nella forma reale (`updates/<nome>.json` per gli
update, `responses/<metodo>[.<variante>].json` per le risposte dei metodi), con dati inventati. `HydrationSnapshotTest`
li passa da `ObjectHydrator` e confronta la **forma** del risultato (classi, liste, quello che resta array) con lo
snapshot salvato in `tests/Fixtures/telegram/snapshots/`.

Serve a impedire che la forma di un valore restituito cambi per caso, come era successo con `ObjectHydrator` nella 3.6.0:
le firme dei metodi le controlla già `check-signatures`, ma questo no. Se il test fallisce e il cambio è voluto, la
forma è cambiata per chi legge i risultati, cioè è una rottura (vedi [VERSIONING.md](../VERSIONING.md)): si decide la
versione, si scrive la voce di CHANGELOG, poi si rigenera con:

```bash
php tools/snapshot-hydration.php
```

Per aggiungere un caso, metti il JSON in `updates/` o `responses/` e lancia lo stesso comando. Nel repository non vanno
mai dati di persone vere.

### Update reali (`real_*.json`)

I file `updates/real_*.json` sono update registrati da un bot di **test** e anonimizzati; contengono quello che Telegram
manda davvero, compresi i campi deprecati. `RealPayloadsTest` fallisce se Telegram manda un campo che i tipi non
modellano e che non è tra i deprecati già noti (sostituiti da un campo moderno, ad esempio `forward_from` da
`forward_origin`). Per aggiungerne altri:

```bash
# 1. messaggi da cui una persona può agire (risposta, bottone, sondaggio) nel gruppo di test
TELEGRAM_TEST_TOKEN=... TELEGRAM_TEST_CHAT_ID=... php tools/capture-updates.php prepare
# 2. registra gli update per 5 minuti mentre agisci nel gruppo; la cartella deve stare FUORI dal repository
TELEGRAM_TEST_TOKEN=... php tools/capture-updates.php record /tmp/raw 300
# 3. sostituisce id, nomi, username, file id e link; fallisce se resta un valore originale
php tools/capture-updates.php sanitize /tmp/raw /tmp/clean
```

Rileggi i file in `/tmp/clean`, copia quelli che servono in `tests/Fixtures/telegram/updates/real_<tipo>_<variante>.json`
e lancia `php tools/snapshot-hydration.php`. Il testo dei messaggi inoltrati viene mascherato, perché è di terzi; quello
scritto nel gruppo di test resta. Usa solo un bot usa-e-getta, senza webhook, mai un token di produzione.

## Test contro le API reali (suite Live)

`tests/Live/` esegue il framework contro il vero Telegram, con un bot **di prova** e un gruppo di prova: `getMe`,
invio, modifica e cancellazione di un messaggio, entità e inoltri idratati come oggetti, un errore API restituito e non
lanciato, upload di un file, `callMany`, informazioni sulla chat. I messaggi inviati hanno un prefisso e vengono
cancellati alla fine (circa otto per esecuzione).

```bash
TELEGRAM_TEST_TOKEN=<token del bot di prova> TELEGRAM_TEST_CHAT_ID=<id del gruppo> vendor/bin/phpunit --testsuite Live
```

Senza le due variabili i test vengono saltati; `phpunit` senza argomenti esegue solo la suite `Unit`. Il bot deve
stare nel gruppo, meglio come amministratore, così può cancellare i propri messaggi. **Non usare mai un bot o una chat
di produzione.** Su GitHub il workflow `live.yml` la lancia ogni notte e a mano, con i segreti `TELEGRAM_TEST_TOKEN` e
`TELEGRAM_TEST_CHAT_ID`; il token non va mai scritto in un file del repository.
