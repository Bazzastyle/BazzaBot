[← README](../../README.en.md) · [🇮🇹 Italiano](../database.md) · 🇬🇧 English

# Database


```php
if ($bot->database !== null) {
    $bot->database->execute(
        'INSERT INTO users (telegram_id, name) VALUES (:id, :name)',
        [['id', $context->update->getFromId(), 'int'], ['name', 'Mario', 'str']],
    );
}
```

If `DB_DRIVER` requires a PDO extension that is not installed, a `ConfigException` is thrown
with the exact name of the extension to enable (e.g. `ext-pdo_sqlite`), instead of a cryptic
PDO error.

Complete example — table creation if it does not exist, insert and select — in the `/note` command of
`examples/updates/message.php`: it uses `$db->pdo()->getAttribute(PDO::ATTR_DRIVER_NAME)` to
choose at runtime the correct auto-increment key syntax (sqlite/pgsql/mysql
differ), then `execute()` for `CREATE TABLE IF NOT EXISTS`/`INSERT` and `query()` for the
`SELECT`, always with parameters bound as `[name, value, type]` tuples (never string
concatenation in the SQL).
