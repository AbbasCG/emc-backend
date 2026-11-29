<?php

namespace Tests\Feature\LifeOs;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\LifeOs\Concerns\BuildsLifeOsFixtures;
use Tests\TestCase;

/**
 * MySQL-only guarantees of the E1 schema: InnoDB, CHECK constraints, byte-exact identifiers.
 * Skipped on SQLite. Run against a local MySQL 8.0 (never production), e.g.
 *   DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=3307 DB_DATABASE=emc_lifeos_test ... \
 *   php artisan test --group=lifeos-mysql
 */
#[Group('lifeos-mysql')]
class LifeOsMysqlSchemaTest extends TestCase
{
    use BuildsLifeOsFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('MySQL-only schema checks.');
        }
    }

    private function assertRejected(callable $write, string $why): void
    {
        try {
            DB::transaction(fn () => $write());
        } catch (QueryException $e) {
            $this->assertContains((int) ($e->errorInfo[1] ?? 0), [1062, 3819, 1452], "{$why}: ".$e->getMessage());

            return;
        }
        $this->fail("Expected MySQL to reject: {$why}");
    }

    public function test_server_matches_production_settings(): void
    {
        $row = DB::selectOne('SELECT VERSION() v, @@transaction_isolation iso, @@innodb_lock_wait_timeout lw, @@sql_mode m');

        $this->assertStringStartsWith('8.0.', $row->v);
        $this->assertSame('REPEATABLE-READ', $row->iso);
        $this->assertSame(50, (int) $row->lw);
        $this->assertSame('ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION', $row->m);
    }

    public function test_tables_are_innodb_with_foreign_keys_and_checks(): void
    {
        $engines = DB::table('information_schema.TABLES')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())->where('TABLE_NAME', 'like', 'lifeos\_%')
            ->pluck('ENGINE', 'TABLE_NAME')->all();
        $this->assertCount(5, $engines);
        $this->assertSame(['InnoDB'], array_values(array_unique($engines)));

        $fks = DB::table('information_schema.REFERENTIAL_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())->where('TABLE_NAME', 'like', 'lifeos\_%')
            ->get(['TABLE_NAME', 'REFERENCED_TABLE_NAME', 'DELETE_RULE'])
            ->map(fn ($r) => "{$r->TABLE_NAME}->{$r->REFERENCED_TABLE_NAME}:{$r->DELETE_RULE}")->sort()->values()->all();

        $this->assertSame([
            'lifeos_assignment_cycles->tickets:CASCADE',
            'lifeos_assignment_cycles->users:SET NULL',
            'lifeos_connections->users:CASCADE',
            'lifeos_delivery_streams->lifeos_assignment_cycles:SET NULL',
            'lifeos_delivery_streams->lifeos_connections:CASCADE',
            'lifeos_delivery_streams->tickets:CASCADE',
            'lifeos_outbox->lifeos_assignment_cycles:SET NULL',
            'lifeos_outbox->lifeos_connections:CASCADE',
            'lifeos_outbox->lifeos_delivery_streams:CASCADE',
            'lifeos_outbox->tickets:CASCADE',
            'lifeos_ticket_states->tickets:CASCADE',
        ], $fks);

        $checks = DB::table('information_schema.CHECK_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())->where('CONSTRAINT_NAME', 'like', 'lifeos\_%')->count();
        $this->assertSame(33, $checks);
    }

    public function test_version_bounds_are_enforced(): void
    {
        $chain = $this->seedFullChain();
        $max = 9007199254740991;

        $this->assertRejected(fn () => $chain['state']->fresh()->update(['version' => $max + 1]), 'ticket version > 2^53-1');
        $this->assertRejected(fn () => $this->lifeosOutbox($chain['stream'], 0), 'outbox version 0');
        $this->assertRejected(fn () => $this->lifeosOutbox($chain['stream'], $max + 1), 'outbox version > 2^53-1');
        $this->assertRejected(fn () => $chain['stream']->fresh()->update(['confirmed_version' => 5, 'required_version' => 4]), 'confirmed > required');
        $this->assertRejected(fn () => $this->lifeosOutbox($chain['stream'], 2, ['connection_generation' => 0]), 'generation 0');
        $this->assertRejected(fn () => $chain['connection']->fresh()->update(['generation' => 0]), 'connection generation 0');

        $this->lifeosOutbox($chain['stream'], $max);
        $this->assertSame($max, (int) DB::table('lifeos_outbox')->max('version'));
    }

    public function test_identifier_formats_are_enforced(): void
    {
        $chain = $this->seedFullChain();
        $user = User::factory()->create();

        $this->assertRejected(fn () => $this->lifeosOutbox($chain['stream'], 2, ['event_id' => 'v1:reserved']), 'v1: event_id');
        $this->assertRejected(fn () => $this->lifeosOutbox($chain['stream'], 2, ['event_id' => '-bad']), 'bad event_id');
        $this->assertRejected(fn () => $this->lifeosCycle($this->lifeosTicket(), null, 1, ['assignment_id' => 'v1:x']), 'v1: assignment_id');
        $this->assertRejected(fn () => $this->lifeosConnection($user, ['owner_ref' => 'own_ABCDEFGHIJKLMNOPQRSTUVWXYZ']), 'uppercase owner_ref');
        $this->assertRejected(fn () => $this->lifeosConnection($user, ['owner_ref' => 'own_abcdefghijklmnopqrstuvwx18']), 'owner_ref outside base32');
        $this->assertRejected(fn () => $this->lifeosConnection($user, ['public_id' => strtoupper((string) Str::uuid())]), 'uppercase public_id');
    }

    public function test_identifiers_are_case_sensitive(): void
    {
        $chain = $this->seedFullChain();
        $this->lifeosOutbox($chain['stream'], 2, ['event_id' => 'evt_ABC']);
        $this->lifeosOutbox($chain['stream'], 3, ['event_id' => 'evt_abc']);

        $this->assertSame(1, DB::table('lifeos_outbox')->where('event_id', 'evt_abc')->count());
    }

    public function test_state_invariants_are_enforced(): void
    {
        $chain = $this->seedFullChain();
        $user = User::factory()->create();

        $this->assertRejected(fn () => $chain['state']->fresh()->update(['closed_at' => now()]), 'closed_at without status');
        $this->assertRejected(fn () => $chain['state']->fresh()->update(['closed_status' => 'resolved']), 'status without closed_at');
        $this->assertRejected(fn () => DB::table('lifeos_ticket_states')->where('id', $chain['state']->id)->update(['closed_at' => now(), 'closed_status' => 'deleted']), 'unknown closed_status');
        $this->assertRejected(fn () => $chain['cycle']->fresh()->update(['ended_at' => now()]), 'ended without version/reason');
        $this->assertRejected(fn () => $chain['cycle']->fresh()->update(['ended_at' => now(), 'ended_version' => 1, 'end_reason' => 'x']), 'ended_version not after start');
        $this->assertRejected(fn () => $chain['stream']->fresh()->update(['lease_token' => (string) Str::uuid()]), 'lease token without expiry');
        $this->assertRejected(fn () => $chain['stream']->fresh()->update(['blocked_at' => now()]), 'blocked without code/hash');
        $this->assertRejected(fn () => $chain['event']->fresh()->update(['status' => 'sending']), 'sending without claim');
        $this->assertRejected(fn () => $chain['event']->fresh()->update(['claim_token' => (string) Str::uuid()]), 'claim without expiry');
        $this->assertRejected(fn () => DB::table('lifeos_outbox')->where('id', $chain['event']->id)->update(['status' => 'lost']), 'unknown outbox status');
        $this->assertRejected(fn () => DB::table('lifeos_outbox')->where('id', $chain['event']->id)->update(['assignment_status' => 'paused']), 'unknown assignment_status');
        $this->assertRejected(fn () => $chain['connection']->fresh()->update(['status' => 'disconnected']), 'disconnected without wipe');
        $this->assertRejected(fn () => $this->lifeosConnection($user, ['secret_encrypted' => null]), 'active without secret');
        $this->assertRejected(fn () => DB::table('lifeos_connections')->where('id', $chain['connection']->id)->update(['title_mode' => 'full']), 'unknown title_mode');
        $this->assertRejected(fn () => $chain['state']->fresh()->update(['sync_required' => true]), 'sync_required without timestamp');
    }

    public function test_foreign_keys_reject_orphans(): void
    {
        $chain = $this->seedFullChain();

        $this->assertRejected(fn () => $this->lifeosOutbox($chain['stream'], 2, ['connection_id' => 999999]), 'unknown connection');
        $this->assertRejected(fn () => $this->lifeosOutbox($chain['stream'], 2, ['stream_id' => 999999]), 'unknown stream');
        $this->assertRejected(fn () => DB::table('lifeos_ticket_states')->insert(['ticket_id' => 999999, 'version' => 0, 'last_cycle_number' => 0, 'sync_required' => 0]), 'unknown ticket');
    }
}
