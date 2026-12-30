🇮🇹 Italiano · [🇬🇧 English](VERSIONING.en.md)

# Politica di versionamento

Il pacchetto segue il [Semantic Versioning](https://semver.org/lang/it/): `MAGGIORE.MINORE.PATCH`.
Da 3.3.0 i tag hanno **tre componenti** (`3.3.0`, non `3.3`).

## Che cos'è l'API pubblica

Coperta dalla politica:

- le classi e i metodi pubblici di `Bot`, `TelegramClient`, `TelegramResponse`, `Router`, `Context`, `Update`,
  `UpdateType`, `Config`, il database, i rate limiter, i logger, le eccezioni e `InputFile`;
- le variabili d'ambiente documentate in `examples/.env.example`;
- le classi in `src/Types/` e i metodi generati, **chiamati con argomenti con nome** (vedi sotto).

Non coperta: tutto ciò che è `private`, i file in `tools/` e `tests/`, il formato dei file di stato
(`rate_limit_*.json`, `webhook_failures_*`) e il testo dei messaggi di log.

## Quando si alza cosa

| Cambia | Versione |
|---|---|
| Correzione di un errore senza cambiare l'API | patch |
| Nuove funzioni, nuovi parametri opzionali **in fondo**, nuova versione delle Bot API senza rimozioni | minore |
| Rimozione o rinomina di un metodo pubblico, parametro che diventa obbligatorio, tipo accettato ristretto, tipo di ritorno diverso, cambio di default che altera il comportamento in modo incompatibile | **maggiore** |
| Variabile d'ambiente nuova con default che mantiene il comportamento di prima | minore |

Un cambio di comportamento voluto (per esempio i retry dei 5xx) va nel CHANGELOG sotto **Modificato** e, quando può
sorprendere, ha una variabile d'ambiente per tornare al comportamento precedente.

## I metodi generati seguono Telegram

I metodi di `GeneratedMethods` riflettono la specifica ufficiale, e Telegram può cambiare l'ordine dei parametri
(con la 10.5.0 `chat_id` è diventato opzionale e `text` è passato al primo posto). Per questo:

- **l'unico uso supportato è con argomenti con nome**: `sendMessage(chat_id: $id, text: 'ciao')`. Un test
  (`NamedArgumentsHygieneTest`) impedisce che il codice e gli esempi del repository facciano diversamente;
- cambiare l'ordine dei parametri o aggiungerne di nuovi **non è una rottura** per chi usa argomenti con nome, ed esce
  in una release minore; va comunque elencato nel CHANGELOG sotto **Rotture** quando rompe le chiamate posizionali;
- **rimuovere** un metodo, un parametro o un tipo di una Bot API è invece una rottura: se Telegram lo annuncia prima,
  il framework lo marca `@deprecated` in una release minore e lo toglie nella maggiore successiva; se Telegram lo
  toglie senza preavviso, la rimozione esce in una release minore ma è in evidenza nel CHANGELOG.

## Cosa il controllo delle firme non vede

Il controllo delle firme guarda i parametri e i tipi dichiarati, non ciò che un metodo restituisce a runtime. Anche un
cambio di **forma dei valori restituiti** (per esempio da array a oggetti tipizzati, come è successo a `ObjectHydrator`
nella 3.6.0) è una rottura per chi li legge, e richiede la versione maggiore. Questo secondo controllo lo fa `HydrationSnapshotTest` (con `tools/snapshot-hydration.php`) sulla forma di ciò che
`ObjectHydrator` costruisce da payload realistici. Prima di rilasciare ci si chiede sempre:
«un codice scritto per la versione precedente continua a funzionare senza modifiche?».

## Come è controllato

`php tools/check-signatures.php` (eseguito da `tools/generate-api.php`, dai test e dalla CI) confronta le firme dei
metodi generati con la baseline `tests/Fixtures/method-signatures.json` e fallisce a ogni cambiamento che può rompere
un chiamante. Serve a rendere la rottura **visibile e deliberata**, non a vietarla: dopo aver deciso la versione e
scritto la voce di CHANGELOG, si registra la nuova baseline con `php tools/snapshot-signatures.php`.

## Procedura di rilascio

1. Spostare le voci di `[Non rilasciato]` sotto la nuova versione, con data, e aggiornare i link in fondo al CHANGELOG.
2. Se ci sono rotture: versione maggiore (o, per le sole chiamate posizionali dei metodi generati, vedi sopra).
3. `composer test`, `composer analyse`, `php tools/check-signatures.php` verdi.
4. `php tools/snapshot-signatures.php` se la baseline cambia, e commit.
5. Tag annotato a tre componenti: `git tag -a 3.3.0 -m "3.3.0"` e `git push origin 3.3.0`.

## Dipendere dal pacchetto

- Una serie si richiede con `"bazzastyle/bazzabot": "^4.0"` (accetta 4.x, mai la 5); per restare sulla 3 si usa `^3.8`
  (o `~3.5.0` per tornare prima della 3.6, vedi il CHANGELOG).
- La serie 2.x è un framework diverso (namespace `BazzaBot`): `^2.7` non riceve mai la 3.x e viceversa.
- Il `composer.lock` del progetto che usa il pacchetto deve puntare alla stessa serie del codice che gira: se il
  lock dice 2.7 ma `vendor/` contiene la 3.x, un `composer install` pulito sostituisce il codice.
