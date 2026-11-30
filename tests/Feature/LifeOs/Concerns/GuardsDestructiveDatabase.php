<?php

namespace Tests\Feature\LifeOs\Concerns;

use Illuminate\Support\ConfigurationUrlParser;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Fail-closed gate for LifeOS tests that run destructive DDL on MySQL (migrate:fresh, down(),
 * DROP TABLE). It runs BEFORE any of them and inspects only configuration — it never opens a
 * connection or sends a statement — and refuses unless every condition holds:
 *
 *   1. the application environment is `testing` AND PHPUnit is running;
 *   2. the effective connection (DB_URL merged over the connection array, exactly as Laravel
 *      resolves it) is the `mysql` driver;
 *   3. the host is 127.0.0.1 or ::1 (NOT "localhost": PDO MySQL turns that into the default unix
 *      socket and ignores the port) and no unix socket is configured;
 *   4. the database name is a dedicated test name (`*_test` or `*_test_*`, lowercase) and does
 *      contain a production/staging/live/development name segment (e.g. emc_prod_test);
 *   5. the database is not the one configured in the project's .env (the developer's own DB).
 *
 * Then, because Laravel may already hold an OPEN connection made with older settings, it closes
 * that connection (DB::purge) and verifies the live one it reopens from the vetted settings:
 * SELECT DATABASE() must be the vetted name, @@port the vetted port, and the session must be TCP
 * (the server reports the client as "host:port"; a socket session has no port). Only that one
 * read-only SELECT runs before the caller's DDL.
 *
 * Anything missing, unparsable or unexpected is a refusal, never a pass.
 */
trait GuardsDestructiveDatabase
{
    /**
     * For tests that are destructive only on MySQL: returns false (nothing to guard) when the
     * default connection is not MySQL, and otherwise runs the gate, which throws if unsafe.
     */
    protected function guardIfDestructiveMysql(): bool
    {
        $config = (array) config('database.connections.'.config('database.default'), []);
        try {
            $driver = (new ConfigurationUrlParser)->parseConfiguration($config)['driver'] ?? null;
        } catch (\Throwable) {
            $driver = 'unparsable';
        }

        if ($driver === 'sqlite') {
            return false; // in-memory SQLite: already enforced by Tests\TestCase
        }

        $this->assertSafeDestructiveDatabase();

        return true;
    }

    /**
     * The exact preparation LifeOsMigrationFailureTest runs: gate FIRST, then migrate, then remove
     * the E1 tables and their migrations row. Public to the guard test so it can prove that an
     * unsafe connection is refused before any of these statements.
     */
    protected function resetLifeOsSchemaForFailureTests(string $migration): void
    {
        $this->assertSafeDestructiveDatabase();

        Artisan::call('migrate', ['--force' => true]);
        (require database_path("migrations/{$migration}.php"))->down();
        DB::table('migrations')->where('migration', $migration)->delete();
    }

    /** Throws before any destructive DDL unless the connection is a dedicated, local test DB. */
    protected function assertSafeDestructiveDatabase(?string $connection = null): void
    {
        $name = $connection ?? (string) config('database.default');

        $config = (array) config("database.connections.{$name}", []);
        $database = self::checkDestructiveDatabaseConfig(
            (string) app()->environment(),
            app()->runningUnitTests(),
            $config,
            self::projectEnvDatabaseName(),
        );
        $port = (int) ((new ConfigurationUrlParser)->parseConfiguration($config)['port'] ?? 3306);

        // Never trust a connection opened before the settings were vetted.
        DB::purge($name);

        $live = (array) DB::connection($name)->selectOne(
            'SELECT DATABASE() AS db, @@port AS port, '
            .'(SELECT HOST FROM information_schema.PROCESSLIST WHERE ID = CONNECTION_ID()) AS client'
        );

        self::checkLiveConnection($live, $database, $port);
    }

    /**
     * Pure check of the live session identity against the vetted settings.
     *
     * @param  array{db?: mixed, port?: mixed, client?: mixed}  $live
     */
    public static function checkLiveConnection(array $live, string $database, int $port): void
    {
        $refuse = fn (string $why) => throw new UnsafeTestDatabaseException(
            "Refusing destructive LifeOS DB test: {$why}"
        );

        $db = $live['db'] ?? null;
        if (! is_string($db) || $db !== $database) {
            $refuse('the live connection is on database '.var_export($db, true)." instead of '{$database}'");
        }

        if ((int) ($live['port'] ?? 0) !== $port) {
            $refuse('the live server listens on port '.var_export($live['port'] ?? null, true)." instead of {$port}");
        }

        if (! is_string($live['client'] ?? null) || ! preg_match('/:\d+\z/', $live['client'])) {
            $refuse('the live session is not TCP (client '.var_export($live['client'] ?? null, true).')');
        }
    }

    /**
     * Pure decision on configuration only. Returns the vetted database name or throws.
     *
     * @param  array<string, mixed>  $config  raw connection array (may contain `url`)
     */
    public static function checkDestructiveDatabaseConfig(
        string $appEnv,
        bool $runningUnitTests,
        array $config,
        ?string $projectEnvDatabase,
    ): string {
        $refuse = fn (string $why) => throw new UnsafeTestDatabaseException(
            "Refusing destructive LifeOS DB test: {$why}"
        );

        if ($appEnv !== 'testing' || ! $runningUnitTests) {
            $refuse("environment is '{$appEnv}', not a PHPUnit 'testing' run");
        }

        if ($config === []) {
            $refuse('connection is not configured');
        }

        try {
            $effective = (new ConfigurationUrlParser)->parseConfiguration($config);
        } catch (\Throwable) {
            $refuse('connection URL could not be parsed');
        }

        if (($effective['driver'] ?? null) !== 'mysql') {
            $refuse('driver is not mysql');
        }

        if (trim((string) ($effective['unix_socket'] ?? '')) !== '') {
            $refuse('a unix socket is configured (it could point at any server)');
        }

        $host = strtolower(trim((string) ($effective['host'] ?? '')));
        if (! in_array($host, ['127.0.0.1', '::1', '[::1]'], true)) {
            $refuse("host '{$host}' is not 127.0.0.1 or ::1 (\"localhost\" would use a unix socket)");
        }

        $database = (string) ($effective['database'] ?? '');
        if (! preg_match('/\A[a-z0-9_]*_test(?:_[a-z0-9_]+)?\z/', $database)) {
            $refuse("database '{$database}' is not a dedicated test database (*_test or *_test_*)");
        }

        $denied = ['prod', 'production', 'live', 'staging', 'stage', 'dev', 'development', 'local', 'main', 'master'];
        if (array_intersect(explode('_', $database), $denied) !== []) {
            $refuse("database '{$database}' looks like a production, staging or development database");
        }

        if ($projectEnvDatabase !== null && $projectEnvDatabase !== '' && strcasecmp($database, $projectEnvDatabase) === 0) {
            $refuse("database '{$database}' is the project's configured .env database");
        }

        return $database;
    }

    /**
     * DB_DATABASE from the project .env FILE (not the process env, which tests override), so the
     * developer's everyday database is always refused even if it happens to end in _test.
     */
    private static function projectEnvDatabaseName(): ?string
    {
        $path = base_path('.env');
        if (! is_file($path) || ! is_readable($path)) {
            return null;
        }

        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            if (preg_match('/\A\s*DB_DATABASE\s*=\s*"?([^"#\s]*)"?/', $line, $m)) {
                return $m[1];
            }
        }

        return null;
    }
}
