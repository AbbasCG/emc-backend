<?php

namespace Tests\Feature\LifeOs;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\ConfigurationUrlParser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\LifeOs\Concerns\GuardsDestructiveDatabase;
use Tests\Feature\LifeOs\Concerns\UnsafeTestDatabaseException;
use Tests\TestCase;

/**
 * The gate against a REAL local MySQL session whose live database differs from the settings it is
 * judged on. The "other" database is the read-only system schema information_schema, so these
 * tests need no extra database and can damage nothing; they run no DDL themselves.
 */
#[Group('lifeos-mysql')]
class LifeOsDestructiveDatabaseLiveGuardTest extends TestCase
{
    use GuardsDestructiveDatabase;

    /** The vetted settings, flattened (DB_URL merged) so they can be altered field by field. */
    private array $vetted;

    private string $name;

    protected function setUp(): void
    {
        parent::setUp();

        if (! $this->guardIfDestructiveMysql()) {
            $this->markTestSkipped('MySQL-only: live connection checks.');
        }

        $this->name = (string) config('database.default');
        $this->vetted = (new ConfigurationUrlParser)->parseConfiguration((array) config("database.connections.{$this->name}"));
    }

    protected function tearDown(): void
    {
        if (isset($this->vetted)) {
            config(["database.connections.{$this->name}" => $this->vetted]);
            DB::purge($this->name);
        }

        parent::tearDown();
    }

    private function liveDatabase(): ?string
    {
        return DB::connection($this->name)->selectOne('SELECT DATABASE() AS d')->d;
    }

    public function test_a_connection_left_open_on_another_database_is_replaced_before_ddl(): void
    {
        // Open a real session on another database, then switch the settings back WITHOUT purging:
        // the settings now look safe while the open session still points elsewhere.
        config(["database.connections.{$this->name}" => ['database' => 'information_schema'] + $this->vetted]);
        DB::purge($this->name);
        $this->assertSame('information_schema', $this->liveDatabase());
        $stalePdo = DB::connection($this->name)->getPdo();

        config(["database.connections.{$this->name}" => $this->vetted]);
        $this->assertSame('information_schema', $this->liveDatabase(), 'precondition: the stale session survives a config change');

        $this->assertSafeDestructiveDatabase();

        $this->assertSame($this->vetted['database'], $this->liveDatabase());
        $this->assertNotSame($stalePdo, DB::connection($this->name)->getPdo(), 'the stale session must not be reused');
    }

    public function test_the_gate_runs_only_its_identity_select_and_lands_on_the_vetted_database(): void
    {
        // An on-connect attempt to switch database is overridden: Laravel's MySQL connector runs
        // `USE <configured database>` after connecting, so a reopened session always lands on the
        // vetted name. The live check still confirms it (and its refusal paths are covered by
        // LifeOsDestructiveDatabaseGuardTest::test_the_live_session_must_match_…).
        config(["database.connections.{$this->name}" => [
            'options' => [PDO::MYSQL_ATTR_INIT_COMMAND => 'USE information_schema'],
        ] + $this->vetted]);
        DB::purge($this->name);

        $statements = [];
        Event::listen(QueryExecuted::class, function (QueryExecuted $q) use (&$statements) {
            $statements[] = $q->sql;
        });

        $this->assertSafeDestructiveDatabase();

        $this->assertCount(1, $statements, 'the gate itself runs a single read-only statement');
        $this->assertStringStartsWith('SELECT DATABASE()', $statements[0]);
        $this->assertSame($this->vetted['database'], $this->liveDatabase());
    }

    public function test_a_live_identity_that_does_not_match_is_refused_before_ddl(): void
    {
        // A mismatch reported by the real server (here: the session's actual port vs a different
        // vetted port) is refused by the same check the gate applies.
        $live = (array) DB::connection($this->name)->selectOne(
            'SELECT DATABASE() AS db, @@port AS port, '
            .'(SELECT HOST FROM information_schema.PROCESSLIST WHERE ID = CONNECTION_ID()) AS client'
        );
        $this->assertMatchesRegularExpression('/:\d+\z/', (string) $live['client'], 'real session is TCP');

        self::checkLiveConnection($live, $this->vetted['database'], (int) $live['port']);

        $this->expectException(UnsafeTestDatabaseException::class);
        self::checkLiveConnection($live, 'emc_other_test', (int) $live['port']);
    }

    public function test_the_failure_test_preparation_runs_on_the_vetted_database_even_after_a_stale_session(): void
    {
        config(["database.connections.{$this->name}" => ['database' => 'information_schema'] + $this->vetted]);
        DB::purge($this->name);
        $this->assertSame('information_schema', $this->liveDatabase());
        config(["database.connections.{$this->name}" => $this->vetted]);

        $this->resetLifeOsSchemaForFailureTests('2026_12_04_000001_create_lifeos_integration_tables');

        // It migrated the vetted test DB (E1 tables removed by the preparation, the rest present)…
        $this->assertSame($this->vetted['database'], $this->liveDatabase());
        $this->assertTrue(DB::connection($this->name)->getSchemaBuilder()->hasTable('tickets'));
        $this->assertFalse(DB::connection($this->name)->getSchemaBuilder()->hasTable('lifeos_outbox'));

        // …and leaves it migrated again for the other classes.
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $this->assertTrue(DB::connection($this->name)->getSchemaBuilder()->hasTable('lifeos_outbox'));
    }
}
