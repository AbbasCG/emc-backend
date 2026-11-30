<?php

namespace Tests\Feature\LifeOs;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\LifeOs\Concerns\GuardsDestructiveDatabase;
use Tests\Feature\LifeOs\Concerns\UnsafeTestDatabaseException;
use Tests\TestCase;

/**
 * The fail-closed gate in front of the destructive LifeOS DB tests. Runs in the default SQLite
 * suite: it never needs (or opens) a MySQL connection.
 */
class LifeOsDestructiveDatabaseGuardTest extends TestCase
{
    use GuardsDestructiveDatabase;

    private const MIGRATION = '2026_12_04_000001_create_lifeos_integration_tables';

    private const SAFE = ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => '3307', 'database' => 'emc_lifeos_test'];

    public function test_a_dedicated_local_mysql_test_database_is_accepted(): void
    {
        $this->assertSame('emc_lifeos_test', self::checkDestructiveDatabaseConfig('testing', true, self::SAFE, 'emc_db'));
        $this->assertSame('emc_test_ci', self::checkDestructiveDatabaseConfig('testing', true, ['host' => '::1', 'database' => 'emc_test_ci'] + self::SAFE, null));

        // The URL is what Laravel actually connects to, so it is what gets vetted.
        $viaUrl = ['driver' => 'mysql', 'host' => 'db.example.com', 'database' => 'emc_db',
            'url' => 'mysql://u:p@127.0.0.1:3307/emc_lifeos_test'];
        $this->assertSame('emc_lifeos_test', self::checkDestructiveDatabaseConfig('testing', true, $viaUrl, 'emc_db'));
    }

    public static function unsafeConfigurations(): array
    {
        $safe = self::SAFE;

        return [
            'production env' => ['production', true, $safe, null],
            'local env' => ['local', true, $safe, null],
            'testing env outside phpunit' => ['testing', false, $safe, null],
            'no connection config' => ['testing', true, [], null],
            'sqlite driver' => ['testing', true, ['driver' => 'sqlite'] + $safe, null],
            'pgsql driver' => ['testing', true, ['driver' => 'pgsql'] + $safe, null],
            'remote host' => ['testing', true, ['host' => 'db.internal.example.com'] + $safe, null],
            'private ip host' => ['testing', true, ['host' => '10.0.0.5'] + $safe, null],
            'localhost (pdo uses the unix socket)' => ['testing', true, ['host' => 'localhost'] + $safe, null],
            'localhost via url' => ['testing', true, $safe + ['url' => 'mysql://u:p@localhost:3307/emc_lifeos_test'], null],
            'empty host' => ['testing', true, ['host' => ''] + $safe, null],
            'unix socket' => ['testing', true, ['unix_socket' => '/var/run/mysqld/mysqld.sock'] + $safe, null],
            'dev database' => ['testing', true, ['database' => 'emc_db'] + $safe, null],
            'no test suffix' => ['testing', true, ['database' => 'emc'] + $safe, null],
            'test as prefix only' => ['testing', true, ['database' => 'test_emc'] + $safe, null],
            'uppercase name' => ['testing', true, ['database' => 'EMC_LIFEOS_TEST'] + $safe, null],
            'production segment' => ['testing', true, ['database' => 'emc_prod_test'] + $safe, null],
            'staging segment' => ['testing', true, ['database' => 'emc_staging_test'] + $safe, null],
            'dev segment' => ['testing', true, ['database' => 'emc_dev_test'] + $safe, null],
            'same as project .env db' => ['testing', true, ['database' => 'shared_test'] + $safe, 'shared_test'],
            'url overrides to production' => ['testing', true, $safe + ['url' => 'mysql://u:p@db.prod.example.com:3306/emc'], null],
            'url overrides to dev db' => ['testing', true, $safe + ['url' => 'mysql://u:p@127.0.0.1:3306/emc_db'], null],
        ];
    }

    #[DataProvider('unsafeConfigurations')]
    public function test_unsafe_configurations_are_refused(string $env, bool $unit, array $config, ?string $projectDb): void
    {
        $this->expectException(UnsafeTestDatabaseException::class);

        self::checkDestructiveDatabaseConfig($env, $unit, $config, $projectDb);
    }

    public function test_the_live_session_must_match_the_vetted_database_port_and_tcp(): void
    {
        self::checkLiveConnection(['db' => 'emc_lifeos_test', 'port' => '3307', 'client' => 'localhost:33824'], 'emc_lifeos_test', 3307);
        self::checkLiveConnection(['db' => 'emc_lifeos_test', 'port' => 3307, 'client' => '127.0.0.1:51000'], 'emc_lifeos_test', 3307);
        $this->addToAssertionCount(2);

        $unsafe = [
            'other database (stale connection)' => ['db' => 'emc_db', 'port' => 3307, 'client' => 'localhost:1'],
            'no database selected' => ['db' => null, 'port' => 3307, 'client' => 'localhost:1'],
            'different server port' => ['db' => 'emc_lifeos_test', 'port' => 3306, 'client' => 'localhost:1'],
            'unix socket session' => ['db' => 'emc_lifeos_test', 'port' => 3307, 'client' => 'localhost'],
            'unknown client' => ['db' => 'emc_lifeos_test', 'port' => 3307],
            'empty row' => [],
        ];
        foreach ($unsafe as $case => $live) {
            try {
                self::checkLiveConnection($live, 'emc_lifeos_test', 3307);
                $this->fail("accepted: {$case}");
            } catch (UnsafeTestDatabaseException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * The real preparation routine of LifeOsMigrationFailureTest (migrate, down, delete) is refused
     * BEFORE any statement: no query is logged and no MySQL connection is even opened. The unsafe
     * connection also points at a closed port, so any attempted DDL would surface as a different
     * (connection) error instead of the gate's exception.
     */
    #[DataProvider('unsafeLiveConnections')]
    public function test_an_unsafe_connection_is_refused_before_any_ddl(string $env, array $mysql): void
    {
        config([
            'database.default' => 'mysql',
            'database.connections.mysql' => $mysql + ['driver' => 'mysql', 'port' => '1', 'username' => 'x', 'password' => 'x', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => ''],
        ]);
        DB::purge('mysql');
        $this->app['env'] = $env;

        $queries = 0;
        // Event::listen, not DB::listen: the latter would itself resolve the default connection.
        Event::listen(QueryExecuted::class, function () use (&$queries) {
            $queries++;
        });

        try {
            $this->resetLifeOsSchemaForFailureTests(self::MIGRATION);
            $this->fail('The destructive preparation ran on an unsafe connection.');
        } catch (UnsafeTestDatabaseException $e) {
            $this->assertStringStartsWith('Refusing destructive LifeOS DB test', $e->getMessage());
        } finally {
            $this->app['env'] = 'testing';
        }

        $this->assertSame(0, $queries, 'no statement may run before the gate');
        $this->assertArrayNotHasKey('mysql', DB::getConnections(), 'no MySQL connection may be opened');
    }

    public static function unsafeLiveConnections(): array
    {
        return [
            'dev database on localhost' => ['testing', ['host' => '127.0.0.1', 'database' => 'emc_db']],
            'remote production host' => ['testing', ['host' => 'db.prod.example.com', 'database' => 'emc_lifeos_test']],
            'url to production' => ['testing', ['host' => '127.0.0.1', 'database' => 'emc_lifeos_test', 'url' => 'mysql://u:p@db.prod.example.com:3306/emc']],
            'safe database but production env' => ['production', ['host' => '127.0.0.1', 'database' => 'emc_lifeos_test']],
        ];
    }

    public function test_the_guard_is_wired_before_every_destructive_step(): void
    {
        $source = fn (string $file) => file_get_contents(__DIR__."/{$file}");

        // Failure test: gate is the first thing in setUp, and tearDown is conditional on it.
        $failure = $source('LifeOsMigrationFailureTest.php');
        $setUp = substr($failure, strpos($failure, 'protected function setUp'));
        $this->assertLessThan(strpos($setUp, 'resetLifeOsSchemaForFailureTests'), strpos($setUp, 'guardIfDestructiveMysql'));
        $this->assertStringContainsString('if ($this->databaseVetted)', $failure);

        // RefreshDatabase (migrate:fresh) classes vet the connection in beforeRefreshingDatabase.
        foreach (['LifeOsFoundationTest.php', 'LifeOsMysqlSchemaTest.php'] as $file) {
            $this->assertMatchesRegularExpression('/function beforeRefreshingDatabase\(\): void\s*\{\s*\$this->guardIfDestructiveMysql\(\);/', $source($file), $file);
        }

        $migration = $source('LifeOsMigrationTest.php');
        $this->assertLessThan(strpos($migration, "artisan('migrate'"), strpos($migration, 'guardIfDestructiveMysql'));
    }
}
