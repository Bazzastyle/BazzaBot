[← README](../README.md) · 🇮🇹 Italiano · [🇬🇧 English](en/design-notes.md)

# Note di design


- Nessun `exit()`/chiamata di rete dentro il layer database: gli errori risalgono sempre come
  `DatabaseException`.
- Il rate limiter di default (`RATE_LIMIT_STORAGE=memory`) tiene i bucket in memoria del processo: è corretto per il
  polling ma non per webhook + PHP-FPM, dove serve `RATE_LIMIT_STORAGE=file` (vedi [Rate limit condiviso tra processi](reliability.md#rate-limit-condiviso-tra-processi)).
- L'allowlist IP del webhook è opzionale e disattivata di default: l'IP sorgente va passato
  esplicitamente da chi integra il framework, mai letto automaticamente da header spoofabili.
- Il logger verso Telegram (`TelegramLogHandler`) usa un client dedicato collegato solo al logger
  su file, per evitare che un'interruzione prolungata di Telegram inneschi un loop di notifiche
  fallite che si rilogano a vicenda.
