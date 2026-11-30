<?php

namespace Tests\Feature\LifeOs;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\LifeOs\Concerns\BuildsLifeOsFixtures;
use Tests\Feature\LifeOs\Concerns\GuardsDestructiveDatabase;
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
    use GuardsDestructiveDatabase;
    use RefreshDatabase;

    /** Fail-closed: migrate:fresh is destructive on MySQL, so vet the connection before it runs. */
    protected function beforeRefreshingDatabase(): void
    {
        $this->guardIfDestructiveMysql();
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('MySQL-only schema checks.');
        }
    }

    /** 3819 = CHECK constraint violated, 1452 = foreign key violated, 1062 = duplicate key. */
    private function assertRejected(callable $write, string $why, int $code = 3819): void
    {
        try {
            DB::transaction(fn () => $write());
        } catch (QueryException $e) {
            $this->assertSame($code, (int) ($e->errorInfo[1] ?? 0), "{$why}: ".$e->getMessage());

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
        $this->assertSame(37, $checks);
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

    public function test_outbox_row_must_match_its_stream_and_body_rules(): void
    {
        $chain = $this->seedFullChain();
        $other = $this->lifeosConnection(User::factory()->create(), ['owner_ref' => 'own_cccccccccccccccccccccccccc']);
        $otherTicket = $this->lifeosTicket();

        $this->assertRejected(fn () => $this->lifeosOutbox($chain['stream'], 2, ['connection_id' => $other->id]), 'stream of another connection', 1452);
        $this->assertRejected(fn () => $this->lifeosOutbox($chain['stream'], 2, ['ticket_id' => $otherTicket->id]), 'stream of another ticket', 1452);
        $this->assertRejected(fn () => $this->lifeosOutbox($chain['stream'], 2, ['body_encrypted' => null]), 'pending row without body');
        $this->assertRejected(fn () => $chain['event']->fresh()->forceFill(['body_purged_at' => now()])->save(), 'purged flag with body kept');
        $chain['event']->fresh()->forceFill(['status' => 'confirmed', 'confirmed_at' => now(), 'body_encrypted' => null, 'body_purged_at' => now()])->save();
        $this->assertNull(DB::table('lifeos_outbox')->value('body_encrypted'));
    }

    public function test_connection_key_formats_and_live_public_id_are_enforced(): void
    {
        $chain = $this->seedFullChain();
        $user = User::factory()->create();

        $this->assertRejected(fn () => $this->lifeosConnection($user, ['account_key' => 'Work']), 'uppercase account_key');
        $this->assertRejected(fn () => $this->lifeosConnection($user, ['account_key' => 'work ']), 'account_key with space');
        $this->assertRejected(fn () => $this->lifeosConnection($user, ['lifeos_host' => 'Life.softbuild.nl']), 'uppercase host');
        $this->assertRejected(fn () => $this->lifeosConnection($user, ['public_id' => $chain['connection']->public_id]), 'live public_id reused', 1062);

        // Distinct-case account keys cannot exist, so "work" is its own identity.
        $this->lifeosConnection($user, ['account_key' => 'work']);
        $this->assertSame(1, DB::table('lifeos_connections')->where('user_id', $user->id)->count());
    }

    public function test_foreign_keys_reject_orphans(): void
    {
        $chain = $this->seedFullChain();

        $this->assertRejected(fn () => $this->lifeosOutbox($chain['stream'], 2, ['connection_id' => 999999]), 'unknown connection', 1452);
        $this->assertRejected(fn () => $this->lifeosOutbox($chain['stream'], 2, ['stream_id' => 999999]), 'unknown stream', 1452);
        $this->assertRejected(fn () => DB::table('lifeos_ticket_states')->insert(['ticket_id' => 999999, 'version' => 0, 'last_cycle_number' => 0, 'sync_required' => 0]), 'unknown ticket', 1452);
    }
}
