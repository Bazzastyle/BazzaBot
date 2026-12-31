[← README](../../README.en.md) · [🇮🇹 Italiano](../database.md) · 🇬🇧 English

# Database

`Bazzastyle\BazzaBot\Database\Connection` is a thin PDO wrapper for **mysql**, **pgsql** and **sqlite**, with runtime driver detection. It is optional: if `DB_DRIVER` is empty, `$bot->database` is `null` and no connection is opened.

## Configuration

```dotenv
DB_DRIVER=mysql        # mysql | pgsql | sqlite
DB_HOST=127.0.0.1      # with sqlite: file path (or :memory:)
DB_PORT=3306
DB_NAME=bot_db
DB_USER=bot
DB_PASSWORD=change-me
DB_CHARSET=utf8mb4
```

If `DB_DRIVER` requires a PDO extension that is not installed, a `ConfigException` is thrown with the exact name of the extension to enable (e.g. `ext-pdo_sqlite`), instead of a cryptic PDO error.

## Usage

All values are passed as **`[name, value, type]` tuples** with type `'str'`, `'int'`, `'bool'` or `'null'`: never concatenate strings into the SQL. Placeholders are named (`:id`).

```php
if ($bot->database !== null) {
    $bot->database->execute(
        'INSERT INTO users (telegram_id, name) VALUES (:id, :name)',
        [['id', $context->update->getFromId(), 'int'], ['name', 'Mario', 'str']],
    );
}
```

| Method | Returns |
|---|---|
| `query(string $sql, array $bindings = [])` | `array` — all (associative) rows of a SELECT |
| `execute(string $sql, array $bindings = [])` | `int` — affected rows (INSERT/UPDATE/DELETE/DDL) |
| `insertAndGetId(string $sql, array $bindings = [])` | `string\|false` — last inserted id |
| `transaction(\Closure $callback)` | the closure's value; commit on return, rollback + rethrow if it throws |
| `pdo()` | the underlying `\PDO` instance for advanced cases |
| `Connection::fromConfig($config)` | builds from `DB_*` |
| `new Connection($driver, $params)` | manual construction (`host`, `port`, `name`, `user`, `password`, `charset`, `path`) |

Every PDO error becomes a `DatabaseException` (no `exit()` or network call inside the database layer).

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

## Complete example: the `/note` command

`examples/updates/message.php` creates the table if it does not exist, inserts and reads. It uses `$db->pdo()->getAttribute(PDO::ATTR_DRIVER_NAME)` to choose at runtime the correct auto-increment key syntax (sqlite, pgsql and mysql differ), then `execute()` for `CREATE TABLE IF NOT EXISTS`/`INSERT` and `query()` for the `SELECT`.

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

> **Note:** the same `Connection` class (with the same API) also ships in [BazzaUserBot](https://github.com/Bazzastyle/BazzaUserBot), in its own namespace.
