<?php

namespace Tests\Feature\LifeOs;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\LifeOs\Concerns\GuardsDestructiveDatabase;
use Tests\TestCase;

/**
 * up → down → up of the E1 migration on the current driver (SQLite in the default suite, MySQL
 * when run against the local MySQL). No RefreshDatabase wrapper: MySQL DDL commits implicitly.
 */
class LifeOsMigrationTest extends TestCase
{
    use GuardsDestructiveDatabase;

    private const TABLES = [
        'lifeos_connections', 'lifeos_ticket_states', 'lifeos_assignment_cycles',
        'lifeos_delivery_streams', 'lifeos_outbox',
    ];

    public function test_migration_runs_up_down_up_without_touching_other_tables(): void
    {
        // Fail-closed gate before migrate/down on anything but in-memory SQLite.
        $this->guardIfDestructiveMysql();

        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $migration = require database_path('migrations/2026_12_04_000001_create_lifeos_integration_tables.php');
        $ticketColumns = Schema::getColumnListing('tickets');

        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), "after up: {$table}");
        }

        $migration->down();
        foreach (self::TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table), "after down: {$table}");
        }
        $this->assertTrue(Schema::hasTable('tickets'));
        $this->assertTrue(Schema::hasTable('users'));

        $migration->up();
        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), "after second up: {$table}");
        }

        $this->assertSame($ticketColumns, Schema::getColumnListing('tickets'));
        if (DB::getDriverName() === 'mysql') {
            $checks = DB::table('information_schema.CHECK_CONSTRAINTS')
                ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())->where('CONSTRAINT_NAME', 'like', 'lifeos\_%')->count();
            $this->assertSame(37, $checks);
        }
    }
}
