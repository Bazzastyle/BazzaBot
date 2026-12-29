<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Database;

use Bazzastyle\BazzaBot\Config\Config;
use Bazzastyle\BazzaBot\Exception\{ConfigException, DatabaseException};

/**
 * PDO wrapper supporting mysql/pgsql/sqlite. Unlike ad-hoc scripts, this
 * layer never calls exit()/die() or reaches out over the network on error:
 * failures always surface as DatabaseException so the caller (or a global
 * exception handler wired by the consuming bot) decides what to do.
 */
final class Connection
{
    private const OPTIONS = [
        \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
        \PDO::ATTR_EMULATE_PREPARES => false,
    ];

    private readonly \PDO $pdo;

    /**
     * Opens the PDO connection with exceptions, associative fetch and native prepared statements.
     *
     * @param string $driver One of "mysql", "pgsql" or "sqlite".
     * @param array<string, mixed> $params host/port/name/user/password/charset/path
     * @throws ConfigException If the driver is unsupported or its PHP extension is not installed.
     * @throws DatabaseException If the connection cannot be established.
     */
    public function __construct(string $driver, array $params)
    {
        DriverDetector::assertAvailable($driver);

        try {
            $this->pdo = new \PDO(
                $this->buildDsn($driver, $params),
                $params['user'] ?? null,
                $params['password'] ?? null,
                self::OPTIONS,
            );
        } catch (\PDOException $e) {
            throw new DatabaseException(sprintf('Unable to connect to database (%s): %s', $driver, $e->getMessage()), 0, $e);
        }
    }

    /**
     * Creates a connection from the DB_* configuration keys.
     *
     * @param Config $config Configuration holding DB_DRIVER, DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASSWORD and DB_CHARSET.
     * @return self The opened connection.
     * @throws ConfigException If DB_DRIVER is missing or the driver is unavailable.
     * @throws DatabaseException If the connection cannot be established.
     */
    public static function fromConfig(Config $config): self
    {
        $driver = $config->getString('DB_DRIVER');
        if ($driver === null || $driver === '') {
            throw new ConfigException('DB_DRIVER is not configured');
        }

        return new self($driver, [
            'host' => $config->getString('DB_HOST'),
            'port' => $config->getInt('DB_PORT'),
            'name' => $config->getString('DB_NAME'),
            'user' => $config->getString('DB_USER'),
            'password' => $config->getString('DB_PASSWORD'),
            'charset' => $config->getString('DB_CHARSET', 'utf8mb4'),
        ]);
    }

    /**
     * Runs a SELECT-like statement and returns every row.
     *
     * @param string $sql SQL with named placeholders.
     * @param array<int, array{0: string, 1: mixed, 2: string}> $bindings Tuples [name, value, 'str'|'int'|'bool'|'null'].
     * @return array<int, array<string, mixed>>
     * @throws DatabaseException On any PDO failure.
     */
    public function query(string $sql, array $bindings = []): array
    {
        return $this->prepareAndBind($sql, $bindings)->fetchAll();
    }

    /**
     * Runs a write statement (INSERT/UPDATE/DELETE/DDL).
     *
     * @param string $sql SQL with named placeholders.
     * @param array<int, array{0: string, 1: mixed, 2: string}> $bindings Tuples [name, value, type].
     * @return int Number of affected rows.
     * @throws DatabaseException On any PDO failure.
     */
    public function execute(string $sql, array $bindings = []): int
    {
        return $this->prepareAndBind($sql, $bindings)->rowCount();
    }

    /**
     * Runs an INSERT and returns the generated id.
     *
     * @param string $sql SQL with named placeholders.
     * @param array<int, array{0: string, 1: mixed, 2: string}> $bindings Tuples [name, value, type].
     * @return string|false Last insert id as reported by the driver, or false if unsupported.
     * @throws DatabaseException On any PDO failure.
     */
    public function insertAndGetId(string $sql, array $bindings = []): string|false
    {
        $this->prepareAndBind($sql, $bindings);

        return $this->pdo->lastInsertId();
    }

    /**
     * Runs a callback inside a transaction.
     *
     * Commits when the callback returns, rolls back and rethrows when it throws.
     *
     * @param \Closure(self): mixed $callback Receives this connection.
     * @return mixed Whatever the callback returns.
     * @throws \Throwable Whatever the callback throws, or a PDOException from begin/commit, after the rollback.
     */
    public function transaction(\Closure $callback): mixed
    {
        $this->pdo->beginTransaction();

        try {
            $result = $callback($this);
            $this->pdo->commit();

            return $result;
        } catch (\Throwable $e) {
            $this->pdo->rollBack();

            throw $e;
        }
    }

    /**
     * Exposes the underlying PDO instance for needs not covered by this wrapper.
     *
     * @return \PDO The underlying PDO instance.
     */
    public function pdo(): \PDO
    {
        return $this->pdo;
    }

    /**
     * Prepares, binds and executes a statement.
     *
     * @param string $sql SQL with named placeholders.
     * @param array<int, array{0: string, 1: mixed, 2: string}> $bindings Tuples [name, value, type].
     * @return \PDOStatement The executed statement.
     * @throws DatabaseException If PDO fails; the message never includes bound values.
     */
    private function prepareAndBind(string $sql, array $bindings): \PDOStatement
    {
        try {
            $stmt = $this->pdo->prepare($sql);
            $this->bindValues($stmt, $bindings);
            $stmt->execute();

            return $stmt;
        } catch (\PDOException $e) {
            throw DatabaseException::fromPdoException($e, $sql);
        }
    }

    /**
     * Binds every tuple to the statement, adding the ":" prefix to names when missing.
     *
     * Unknown types are bound as strings.
     *
     * @param \PDOStatement $stmt Prepared statement to bind to.
     * @param array<int, array{0: string, 1: mixed, 2: string}> $bindings Tuples [name, value, type].
     */
    private function bindValues(\PDOStatement $stmt, array $bindings): void
    {
        foreach ($bindings as [$name, $value, $type]) {
            $paramType = match ($type) {
                'int' => \PDO::PARAM_INT,
                'bool' => \PDO::PARAM_BOOL,
                'null' => \PDO::PARAM_NULL,
                default => \PDO::PARAM_STR,
            };

            $placeholder = str_starts_with($name, ':') ? $name : ':' . $name;
            $stmt->bindValue($placeholder, $value, $paramType);
        }
    }

    /**
     * Builds the PDO DSN string for a driver, applying per-driver defaults.
     *
     * @param string $driver One of "mysql", "pgsql" or "sqlite".
     * @param array<string, mixed> $params Connection parameters.
     * @return string The DSN string.
     * @throws ConfigException If the driver is not supported.
     */
    private function buildDsn(string $driver, array $params): string
    {
        return match ($driver) {
            'mysql' => sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=%s',
                $params['host'] ?? '127.0.0.1',
                $params['port'] ?? 3306,
                $params['name'] ?? '',
                $params['charset'] ?? 'utf8mb4',
            ),
            'pgsql' => sprintf(
                'pgsql:host=%s;port=%d;dbname=%s',
                $params['host'] ?? '127.0.0.1',
                $params['port'] ?? 5432,
                $params['name'] ?? '',
            ),
            'sqlite' => sprintf('sqlite:%s', $params['path'] ?? $params['host'] ?? ':memory:'),
            default => throw new ConfigException(sprintf('Unsupported database driver: "%s"', $driver)),
        };
    }
}
