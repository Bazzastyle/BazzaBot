[← README](../README.md) · 🇮🇹 Italiano · [🇬🇧 English](en/database.md)

# Database

`Bazzastyle\BazzaBot\Database\Connection` è un sottile wrapper PDO per **mysql**, **pgsql** e **sqlite**, con rilevamento del driver a runtime. È opzionale: se `DB_DRIVER` è vuoto, `$bot->database` è `null` e non viene aperta nessuna connessione.

## Configurazione

```dotenv
DB_DRIVER=mysql        # mysql | pgsql | sqlite
DB_HOST=127.0.0.1      # con sqlite: percorso del file (o :memory:)
DB_PORT=3306
DB_NAME=bot_db
DB_USER=bot
DB_PASSWORD=change-me
DB_CHARSET=utf8mb4
```

Se `DB_DRIVER` richiede un'estensione PDO non installata viene lanciata una `ConfigException` con il nome esatto dell'estensione da abilitare (ad es. `ext-pdo_sqlite`), invece di un criptico errore PDO.

## Uso

Tutti i valori si passano come **tuple `[nome, valore, tipo]`** con tipo `'str'`, `'int'`, `'bool'` o `'null'`: mai concatenare stringhe nell'SQL. I segnaposto sono nominati (`:id`).

```php
if ($bot->database !== null) {
    $bot->database->execute(
        'INSERT INTO users (telegram_id, name) VALUES (:id, :name)',
        [['id', $context->update->getFromId(), 'int'], ['name', 'Mario', 'str']],
    );
}
```

| Metodo | Restituisce |
|---|---|
| `query(string $sql, array $bindings = [])` | `array` — tutte le righe (associative) di una SELECT |
| `execute(string $sql, array $bindings = [])` | `int` — righe interessate (INSERT/UPDATE/DELETE/DDL) |
| `insertAndGetId(string $sql, array $bindings = [])` | `string\|false` — ultimo id inserito |
| `transaction(\Closure $callback)` | il valore della closure; commit al ritorno, rollback + rilancio se lancia |
| `pdo()` | l'istanza `\PDO` sottostante per i casi avanzati |
| `Connection::fromConfig($config)` | costruisce da `DB_*` |
| `new Connection($driver, $params)` | costruzione manuale (`host`, `port`, `name`, `user`, `password`, `charset`, `path`) |

Ogni errore PDO diventa una `DatabaseException` (mai un `exit()` o una chiamata di rete dal livello database).

```php
$db = $bot->database;

$id = $db->insertAndGetId(
    'INSERT INTO orders (user_id, total) VALUES (:u, :t)',
    [['u', 42, 'int'], ['t', 1999, 'int']],
);

$db->transaction(function ($db) use ($id): void {
    $db->execute('UPDATE stock SET qty = qty - 1 WHERE id = :id', [['id', 7, 'int']]);
    $db->execute('UPDATE orders SET status = :s WHERE id = :id', [['s', 'paid', 'str'], ['id', (int) $id, 'int']]);
});
```

## Esempio completo: il comando `/note`

`examples/updates/message.php` crea la tabella se non esiste, inserisce e legge. Usa `$db->pdo()->getAttribute(PDO::ATTR_DRIVER_NAME)` per scegliere a runtime la sintassi corretta della chiave auto-incrementante (sqlite, pgsql e mysql differiscono), poi `execute()` per `CREATE TABLE IF NOT EXISTS`/`INSERT` e `query()` per la `SELECT`.

```php
$primaryKey = match ($db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME)) {
    'sqlite' => 'INTEGER PRIMARY KEY AUTOINCREMENT',
    'pgsql'  => 'SERIAL PRIMARY KEY',
    default  => 'INT AUTO_INCREMENT PRIMARY KEY', // mysql
};

$db->execute("CREATE TABLE IF NOT EXISTS notes (id {$primaryKey}, user_id INTEGER NOT NULL, text TEXT NOT NULL, created_at INTEGER NOT NULL)");

$db->execute(
    'INSERT INTO notes (user_id, text, created_at) VALUES (:user_id, :text, :created_at)',
    [['user_id', $userId, 'int'], ['text', $args, 'str'], ['created_at', time(), 'int']],
);

$notes = $db->query(
    'SELECT text FROM notes WHERE user_id = :user_id ORDER BY id DESC LIMIT 5',
    [['user_id', $userId, 'int']],
);
```

> **Nota:** la stessa classe `Connection` (con la stessa API) è presente anche in [BazzaUserBot](https://github.com/Bazzastyle/BazzaUserBot), nel suo namespace.
