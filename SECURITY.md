# Security policy

🇬🇧 English · 🇮🇹 [Italiano](#politica-di-sicurezza)

## Supported versions

Security fixes go into the latest release of the current major version (see [VERSIONING.md](VERSIONING.en.md)).
Older versions are not patched: update to the latest release of the line you use or to the next major.

## Reporting a vulnerability

Please **do not open a public issue** for a security problem. Report it privately through GitHub:
[Report a vulnerability](https://github.com/Bazzastyle/BazzaBot/security/advisories/new)
(repository **Security** tab → **Report a vulnerability**).

Include the version, what you can do with it, and the smallest example that shows it. This is a one-person project,
so answers are best effort: you should get a first reply within a few days, and a fix or a decision within weeks,
depending on severity. A fix is published as a new release and credited to you if you wish.

## Scope

In scope: the code of this package (request validation of the webhook, secret token and IP checks, rate limiting,
file handling, database access, token and secret handling in logs). Out of scope: bots built with the framework
(their own handlers and configuration), Telegram itself, and the dependencies of the package, which should be
reported to their own projects.

---

## Politica di sicurezza

### Versioni supportate

Le correzioni di sicurezza entrano nell'ultima release della major corrente (vedi [VERSIONING.md](VERSIONING.md)).
Le versioni precedenti non ricevono patch: aggiorna all'ultima release della linea che usi o alla major successiva.

### Segnalare una vulnerabilità

**Non aprire una issue pubblica** per un problema di sicurezza. Segnalalo in privato da GitHub:
[Report a vulnerability](https://github.com/Bazzastyle/BazzaBot/security/advisories/new)
(scheda **Security** del repository → **Report a vulnerability**).

Indica la versione, cosa si riesce a ottenere e l'esempio più piccolo che lo mostra. È un progetto di una persona sola:
le risposte sono al meglio delle possibilità, una prima risposta entro pochi giorni e una correzione o una decisione
entro settimane, secondo la gravità. La correzione esce come nuova release, con il tuo nome se vuoi.

### Ambito

Rientra il codice di questo pacchetto (validazione delle richieste del webhook, controlli di secret token e IP, rate
limiting, gestione dei file, accesso al database, gestione di token e segreti nei log). Non rientrano i bot costruiti
con il framework (i loro handler e la loro configurazione), Telegram stesso e le dipendenze del pacchetto, che vanno
segnalate ai rispettivi progetti.
