<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Unit\Database;

use Bazzastyle\BazzaBot\Database\{Connection, DriverDetector};
use Bazzastyle\BazzaBot\Config\Config;
use Bazzastyle\BazzaBot\Exception\{ConfigException, DatabaseException};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConnectionTest extends TestCase
{
    public function testUnavailableDriverThrowsClearConfigException(): void
    {
        if (DriverDetector::isAvailable('sqlite')) {
            self::markTestSkipped('ext-pdo_sqlite is installed here; this test targets the missing-driver path.');
        }

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessageMatches('/pdo_sqlite/');

        new Connection('sqlite', ['path' => ':memory:']);
    }

    public function testSqliteCrudAndTransactionRollbackWhenDriverAvailable(): void
    {
        if (!DriverDetector::isAvailable('sqlite')) {
            self::markTestSkipped('ext-pdo_sqlite is not installed in this environment.');
        }

        $connection = new Connection('sqlite', ['path' => ':memory:']);
        $connection->execute('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
        $connection->execute('INSERT INTO users (name) VALUES (:name)', [['name', 'Mario', 'str']]);

        $rows = $connection->query('SELECT * FROM users');
        self::assertCount(1, $rows);
        self::assertSame('Mario', $rows[0]['name']);

        try {
            $connection->transaction(function (Connection $c): void {
                $c->execute('INSERT INTO users (name) VALUES (:name)', [['name', 'Luigi', 'str']]);
                throw new \RuntimeException('force rollback');
            });
            self::fail('Expected exception was not thrown');
        } catch (\RuntimeException) {
            // expected: transaction() must re-throw after rollback
        }

        self::assertCount(1, $connection->query('SELECT * FROM users'));
    }

    public function testFromConfigRequiresDriver(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('DB_DRIVER is not configured');

        Connection::fromConfig(new Config([]));
    }

    public function testFromConfigBuildsSqliteConnection(): void
    {
        $connection = Connection::fromConfig(new Config(['DB_DRIVER' => 'sqlite', 'DB_HOST' => ':memory:']));

        self::assertSame([['one' => 1]], $connection->query('SELECT 1 AS one'));
        self::assertSame('sqlite', $connection->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME));
    }

    public function testInsertAndGetIdBindsAllTypes(): void
    {
        $c = new Connection('sqlite', ['path' => ':memory:']);
        $c->execute('CREATE TABLE t (id INTEGER PRIMARY KEY, a TEXT, b INTEGER, c INTEGER, d TEXT)');

        $id = $c->insertAndGetId(
            'INSERT INTO t (a, b, c, d) VALUES (:a, :b, :c, :d)',
            [['a', 'x', 'str'], [':b', 7, 'int'], ['c', true, 'bool'], ['d', null, 'null']],
        );

        self::assertSame('1', $id);
        $row = $c->query('SELECT * FROM t')[0];
        self::assertSame('x', $row['a']);
        self::assertSame(7, $row['b']);
        self::assertSame(1, $row['c']);
        self::assertNull($row['d']);
    }

    public function testTransactionCommitsAndReturnsCallbackResult(): void
    {
        $c = new Connection('sqlite', ['path' => ':memory:']);
        $c->execute('CREATE TABLE t (v TEXT)');

        $result = $c->transaction(function (Connection $c): string {
            $c->execute('INSERT INTO t (v) VALUES (:v)', [['v', 'ok', 'str']]);

            return 'done';
        });

        self::assertSame('done', $result);
        self::assertCount(1, $c->query('SELECT * FROM t'));
    }

    public function testFailedQueryIsWrappedWithoutBoundValues(): void
    {
        $c = new Connection('sqlite', ['path' => ':memory:']);

        try {
            $c->execute('INSERT INTO missing (v) VALUES (:v)', [['v', 'TOP-SECRET', 'str']]);
            self::fail('DatabaseException expected');
        } catch (DatabaseException $e) {
            self::assertStringContainsString('INSERT INTO missing', $e->getMessage());
            self::assertStringNotContainsString('TOP-SECRET', $e->getMessage());
            self::assertInstanceOf(\PDOException::class, $e->getPrevious());
        }
    }

    public function testConnectionFailureIsWrapped(): void
    {
        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage('Unable to connect to database (sqlite)');

        new Connection('sqlite', ['path' => '/nonexistent-dir/x/db.sqlite']);
    }

    public function testEachBindingTypeReachesTheDriverWithItsOwnType(): void
    {
        $c = new Connection('sqlite', ['path' => ':memory:']);

        $row = $c->query(
            'SELECT typeof(:s) AS s, typeof(:i) AS i, typeof(:b) AS b, typeof(:n) AS n, typeof(:o) AS o',
            [['s', 'x', 'str'], ['i', 7, 'int'], ['b', true, 'bool'], ['n', null, 'null'], ['o', 5, 'unknown']],
        )[0];

        self::assertSame(['s' => 'text', 'i' => 'integer', 'b' => 'integer', 'n' => 'null', 'o' => 'text'], $row, 'unknown types are bound as strings');
    }

    public function testAnUnknownDriverIsReportedAsUnavailableBeforeAnyConnectionAttempt(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('PDO driver "oracle" is not available');

        new Connection('oracle', []);
    }

    public function testAConnectionFailureHasNoErrorCodeOfItsOwn(): void
    {
        try {
            new Connection('sqlite', ['path' => '/nonexistent-dir/x/db.sqlite']);
            self::fail('DatabaseException expected');
        } catch (DatabaseException $e) {
            self::assertSame(0, $e->getCode());
            self::assertInstanceOf(\PDOException::class, $e->getPrevious());
        }
    }

    /**
     * @param array<string, mixed> $params
     */
    #[DataProvider('dsnCases')]
    public function testBuildDsn(string $driver, array $params, string $expected): void
    {
        $c = (new \ReflectionClass(Connection::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(Connection::class, 'buildDsn');

        self::assertSame($expected, $method->invoke($c, $driver, $params));
    }

    /** @return array<string, array{0: string, 1: array<string, mixed>, 2: string}> */
    public static function dsnCases(): array
    {
        return [
            'mysql defaults' => ['mysql', [], 'mysql:host=127.0.0.1;port=3306;dbname=;charset=utf8mb4'],
            'mysql custom' => ['mysql', ['host' => 'db', 'port' => 3307, 'name' => 'app', 'charset' => 'latin1'], 'mysql:host=db;port=3307;dbname=app;charset=latin1'],
            'pgsql defaults' => ['pgsql', [], 'pgsql:host=127.0.0.1;port=5432;dbname='],
            'pgsql custom' => ['pgsql', ['host' => 'pg', 'port' => 5433, 'name' => 'app'], 'pgsql:host=pg;port=5433;dbname=app'],
            'sqlite path' => ['sqlite', ['path' => '/tmp/a.db'], 'sqlite:/tmp/a.db'],
            'sqlite host fallback' => ['sqlite', ['host' => 'h.db'], 'sqlite:h.db'],
            'sqlite default' => ['sqlite', [], 'sqlite::memory:'],
        ];
    }

    public function testBuildDsnRejectsUnsupportedDriver(): void
    {
        $c = (new \ReflectionClass(Connection::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(Connection::class, 'buildDsn');

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('Unsupported database driver');

        $method->invoke($c, 'oracle', []);
    }
}
