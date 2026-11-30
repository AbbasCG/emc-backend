<?php

namespace Tests\Feature\LifeOs;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\LifeOs\Concerns\GuardsDestructiveDatabase;
use Tests\TestCase;

/**
 * What happens on a real MySQL when the E1 migration fails half-way.
 *
 * MySQL DDL is NOT transactional: each CREATE/ALTER commits on its own, so there is no atomic
 * rollback. The migration instead runs a compensating cleanup that drops exactly the tables it
 * created in that run. These tests inject real failures through the real migrator and check:
 * no partial LifeOS tables remain, a same-named pre-existing table is never dropped, the
 * migration is not recorded, and a plain re-run then succeeds.
 *
 * Failures are injected with schema-wide name collisions (CHECK and foreign-key names are unique
 * per schema in MySQL 8), so the migration code itself is exercised unchanged.
 */
#[Group('lifeos-mysql')]
class LifeOsMigrationFailureTest extends TestCase
{
    use GuardsDestructiveDatabase;

    private const MIGRATION = '2026_12_04_000001_create_lifeos_integration_tables';

    private const PATH = 'database/migrations/'.self::MIGRATION.'.php';

    private const TABLES = [
        'lifeos_connections', 'lifeos_ticket_states', 'lifeos_assignment_cycles',
        'lifeos_delivery_streams', 'lifeos_outbox',
    ];

    /** Set only after the fail-closed gate passed; tearDown does nothing destructive otherwise. */
    private bool $databaseVetted = false;

    protected function setUp(): void
    {
        parent::setUp();

        // Fail-closed gate BEFORE any migrate/down/DROP. A non-MySQL default (the in-memory
        // SQLite suite) is skipped; any MySQL that is not a dedicated local *_test DB throws.
        if (! $this->guardIfDestructiveMysql()) {
            $this->markTestSkipped('MySQL-only: DDL failure behaviour.');
        }

        // Start each case without the E1 tables and without its migrations row (gate runs again).
        $this->resetLifeOsSchemaForFailureTests(self::MIGRATION);
        $this->databaseVetted = true;
    }

    protected function tearDown(): void
    {
        if ($this->databaseVetted) {
            DB::statement('DROP TABLE IF EXISTS `zz_lifeos_fk_blocker`');
            DB::statement('DROP TABLE IF EXISTS `zz_lifeos_check_blocker`');
            // Leave the schema migrated for the other test classes.
            Artisan::call('migrate', ['--path' => self::PATH, '--force' => true]);
        }

        parent::tearDown();
    }

    private function migrateE1(): void
    {
        Artisan::call('migrate', ['--path' => self::PATH, '--force' => true]);
    }

    private function assertMigrateFails(int $mysqlError): void
    {
        try {
            $this->migrateE1();
        } catch (QueryException $e) {
            $this->assertSame($mysqlError, (int) ($e->errorInfo[1] ?? 0), $e->getMessage());

            return;
        }
        $this->fail('The migration was expected to fail.');
    }

    private function lifeosTables(): array
    {
        return DB::table('information_schema.TABLES')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())->where('TABLE_NAME', 'like', 'lifeos\_%')
            ->orderBy('TABLE_NAME')->pluck('TABLE_NAME')->all();
    }

    private function lifeosChecks(): int
    {
        return DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())->where('CONSTRAINT_TYPE', 'CHECK')
            ->where('TABLE_NAME', 'like', 'lifeos\_%')->count();
    }

    private function isRecorded(): bool
    {
        return DB::table('migrations')->where('migration', self::MIGRATION)->exists();
    }

    private function assertCleanRetrySucceeds(): void
    {
        $this->migrateE1();

        $this->assertSame(collect(self::TABLES)->sort()->values()->all(), $this->lifeosTables());
        $this->assertSame(37, $this->lifeosChecks());
        $this->assertTrue($this->isRecorded());
    }

    public function test_a_failing_check_constraint_leaves_no_partial_tables_and_a_retry_succeeds(): void
    {
        // The LAST check the migration adds: all five tables and 36 checks exist when it fails.
        DB::statement('CREATE TABLE `zz_lifeos_check_blocker` (x INT, CONSTRAINT `lifeos_outbox_applied_chk` CHECK (x > 0))');

        $this->assertMigrateFails(3822); // ER_CHECK_CONSTRAINT_DUP_NAME

        $this->assertSame([], $this->lifeosTables());
        $this->assertSame(0, $this->lifeosChecks());
        $this->assertFalse($this->isRecorded());
        $this->assertTrue(Schema::hasTable('zz_lifeos_check_blocker'), 'an unrelated table must survive');

        // Retrying while the cause is still there fails the same clean way (no "table exists").
        $this->assertMigrateFails(3822);
        $this->assertSame([], $this->lifeosTables());

        DB::statement('DROP TABLE `zz_lifeos_check_blocker`');
        $this->assertCleanRetrySucceeds();
    }

    public function test_a_failure_after_create_table_inside_one_table_definition_is_cleaned_up(): void
    {
        // Laravel creates lifeos_outbox, then adds its composite FK by a separate ALTER: the FK
        // name collides, so the table exists when that statement fails.
        DB::statement('CREATE TABLE `zz_lifeos_fk_blocker` (user_id BIGINT UNSIGNED, '
            .'CONSTRAINT `lifeos_outbox_stream_identity_fk` FOREIGN KEY (user_id) REFERENCES users (id))');

        try {
            $this->migrateE1();
            $this->fail('The migration was expected to fail.');
        } catch (QueryException $e) {
            $this->assertContains((int) ($e->errorInfo[1] ?? 0), [1826, 1022, 1005], $e->getMessage());
        }

        $this->assertSame([], $this->lifeosTables());
        $this->assertFalse($this->isRecorded());

        DB::statement('DROP TABLE `zz_lifeos_fk_blocker`');
        $this->assertCleanRetrySucceeds();
    }

    public function test_a_pre_existing_table_with_the_same_name_is_never_dropped(): void
    {
        DB::statement('CREATE TABLE `lifeos_delivery_streams` (id BIGINT UNSIGNED PRIMARY KEY, note VARCHAR(20))');
        DB::table('lifeos_delivery_streams')->insert(['id' => 1, 'note' => 'keep me']);

        $this->assertMigrateFails(1050); // ER_TABLE_EXISTS_ERROR

        // The three tables created before the clash are gone; the foreign table and its data stay.
        $this->assertSame(['lifeos_delivery_streams'], $this->lifeosTables());
        $this->assertSame('keep me', DB::table('lifeos_delivery_streams')->value('note'));
        $this->assertFalse($this->isRecorded());

        DB::statement('DROP TABLE `lifeos_delivery_streams`');
        $this->assertCleanRetrySucceeds();
    }
}
