[← README](../README.md) · 🇮🇹 Italiano · [🇬🇧 English](en/database.md)

# Database


```php
if ($bot->database !== null) {
    $bot->database->execute(
        'INSERT INTO users (telegram_id, name) VALUES (:id, :name)',
        [['id', $context->update->getFromId(), 'int'], ['name', 'Mario', 'str']],
    );
}
```

Se `DB_DRIVER` richiede un'estensione PDO non installata, viene lanciata una `ConfigException`
con il nome esatto dell'estensione da abilitare (es. `ext-pdo_sqlite`), invece di un errore PDO
criptico.

Esempio completo — creazione tabella se non esiste, insert e select — nel comando `/note` di
`examples/updates/message.php`: usa `$db->pdo()->getAttribute(PDO::ATTR_DRIVER_NAME)` per
scegliere a runtime la sintassi della chiave auto-incrementante corretta (sqlite/pgsql/mysql
differiscono), poi `execute()` per `CREATE TABLE IF NOT EXISTS`/`INSERT` e `query()` per il
`SELECT`, sempre con parametri legati come tuple `[nome, valore, tipo]` (mai concatenazione di
stringhe nell'SQL).
