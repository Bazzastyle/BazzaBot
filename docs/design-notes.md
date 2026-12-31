[← README](../README.md) · 🇮🇹 Italiano · [🇬🇧 English](en/design-notes.md)

# Note di design

- Nessun `exit()` né chiamata di rete nel livello database: gli errori risalgono sempre come `DatabaseException`.
- Il rate limiter di default (`RATE_LIMIT_STORAGE=memory`) tiene i bucket nella memoria del processo: corretto per il polling ma non per webhook + PHP-FPM, dove serve `RATE_LIMIT_STORAGE=file`.
- L'allowlist IP del webhook è opzionale e disattivata di default: l'IP sorgente va passato esplicitamente da chi integra il framework, mai letto in automatico da header falsificabili.
- Il logger Telegram (`TelegramLogHandler`) usa un client dedicato collegato solo al logger su file, per impedire che un blackout prolungato di Telegram scateni un ciclo di notifiche fallite che si loggano a vicenda.
- Nessun container di dependency injection, nessun event loop: `Bot` è solo zucchero sintattico su pezzi indipendenti.
- Il codice generato (`Types/`, `GeneratedMethods`, `TypeRegistry`) non si modifica a mano; la compatibilità è garantita da snapshot e test, non dalla speranza.

## Checklist di sicurezza per i tuoi bot

- Imposta sempre `TELEGRAM_WEBHOOK_SECRET` (senza, il webhook non è autenticato).
- Tieni `.env` fuori dal webroot e dal controllo di versione; la cartella `var/` non deve essere servita dal web.
- Proteggi `setup.php` con `SETUP_ACCESS_TOKEN` o cancellalo dopo l'uso.
- Usa sempre i parametri legati (`[nome, valore, tipo]`) nelle query: mai concatenare input utente nell'SQL.
- Verifica `$bot->admins->isAdmin()` prima di ogni comando privilegiato.
- Con `TELEGRAM_ALLOWED_IP_CHECK=true` passa a `handleWebhook()` l'IP **reale** secondo la tua topologia di rete.
