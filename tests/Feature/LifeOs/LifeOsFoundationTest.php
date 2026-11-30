<?php

namespace Tests\Feature\LifeOs;

use App\Integrations\LifeOs\Enums\ConnectionStatus;
use App\Integrations\LifeOs\Enums\OutboxStatus;
use App\Integrations\LifeOs\LifeOsFeature;
use App\Integrations\LifeOs\Models\AssignmentCycle;
use App\Integrations\LifeOs\Models\Connection;
use App\Integrations\LifeOs\Models\DeliveryStream;
use App\Integrations\LifeOs\Models\OutboxEvent;
use App\Integrations\LifeOs\Models\TicketState;
use App\Models\User;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\LifeOs\Concerns\BuildsLifeOsFixtures;
use Tests\Feature\LifeOs\Concerns\GuardsDestructiveDatabase;
use Tests\TestCase;

/**
 * Phase E1 — schema, models and gate of the LifeOS integration. Runs on the default SQLite suite
 * and, unchanged, on MySQL (see LifeOsMysqlSchemaTest for the MySQL-only guarantees).
 */
class LifeOsFoundationTest extends TestCase
{
    use BuildsLifeOsFixtures;
    use GuardsDestructiveDatabase;
    use RefreshDatabase;

    /** Fail-closed: migrate:fresh is destructive on MySQL, so vet the connection before it runs. */
    protected function beforeRefreshingDatabase(): void
    {
        $this->guardIfDestructiveMysql();
    }

    private const TABLES = [
        'lifeos_connections', 'lifeos_ticket_states', 'lifeos_assignment_cycles',
        'lifeos_delivery_streams', 'lifeos_outbox',
    ];

    private function assertRejected(callable $write, string $why): void
    {
        try {
            DB::transaction(fn () => $write());
        } catch (QueryException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail("Expected the database to reject: {$why}");
    }

    // ── tables ──────────────────────────────────────────────────────────────

    public function test_all_five_tables_exist_with_key_columns(): void
    {
        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
        }

        $this->assertTrue(Schema::hasColumns('lifeos_connections', ['generation', 'owner_ref', 'account_key', 'secret_encrypted', 'circuit_state', 'live_marker']));
        $this->assertTrue(Schema::hasColumns('lifeos_ticket_states', ['version', 'closed_at', 'closed_status', 'sync_required']));
        $this->assertTrue(Schema::hasColumns('lifeos_assignment_cycles', ['assignment_id', 'cycle_number', 'started_version', 'ended_version', 'open_marker']));
        $this->assertTrue(Schema::hasColumns('lifeos_delivery_streams', [
            'required_version', 'confirmed_version', 'sync_required', 'blocked_at', 'blocked_error_code',
            'blocked_content_sha256', 'lease_token', 'lease_until', 'leased_generation',
        ]));
        $this->assertTrue(Schema::hasColumns('lifeos_outbox', [
            'event_id', 'version', 'connection_generation', 'body_encrypted', 'content_sha256',
            'claim_token', 'claimed_until', 'status', 'next_attempt_at',
        ]));
    }

    public function test_tickets_table_is_not_modified(): void
    {
        foreach (Schema::getColumnListing('tickets') as $column) {
            $this->assertStringNotContainsString('lifeos', $column);
        }
    }

    // ── feature gate ───────────────────────────────────────────────────────

    public function test_integration_is_off_by_default_and_nobody_is_allowed(): void
    {
        $user = User::factory()->create();

        $this->assertFalse(config('lifeos.enabled'));
        $this->assertSame([], config('lifeos.allowed_user_ids'));
        $this->assertFalse(LifeOsFeature::enabled());
        $this->assertFalse(LifeOsFeature::enabledFor($user));
    }

    public function test_allowlist_is_required_even_when_enabled(): void
    {
        [$allowed, $other] = [User::factory()->create(), User::factory()->create()];
        config(['lifeos.enabled' => true, 'lifeos.allowed_user_ids' => []]);
        $this->assertFalse(LifeOsFeature::enabledFor($allowed));

        config(['lifeos.allowed_user_ids' => [$allowed->id]]);
        $this->assertTrue(LifeOsFeature::enabledFor($allowed));
        $this->assertTrue(LifeOsFeature::enabledFor($allowed->id));
        $this->assertFalse(LifeOsFeature::enabledFor($other));
        $this->assertFalse(LifeOsFeature::enabledFor(null));

        config(['lifeos.enabled' => false]);
        $this->assertFalse(LifeOsFeature::enabledFor($allowed));
    }

    public function test_only_the_exact_allowed_host_passes(): void
    {
        $this->assertSame(['life.softbuild.nl'], config('lifeos.allowed_hosts'));
        $this->assertTrue(LifeOsFeature::allowsHost('life.softbuild.nl'));
        $this->assertTrue(LifeOsFeature::allowsHost('LIFE.softbuild.nl'));

        foreach (['', 'softbuild.nl', 'evil.life.softbuild.nl', 'life.softbuild.nl.', 'life.softbuild.nl:443',
            ' life.softbuild.nl', 'life.softbuild.nl.evil.com', '127.0.0.1', null] as $host) {
            $this->assertFalse(LifeOsFeature::allowsHost($host), var_export($host, true));
        }
    }

    // ── encryption & serialization ─────────────────────────────────────────

    public function test_secret_and_outbox_body_are_encrypted_at_rest_and_hidden(): void
    {
        $chain = $this->seedFullChain();
        $secret = $chain['connection']->secret_encrypted;
        $body = $chain['event']->body_encrypted;

        $rawSecret = DB::table('lifeos_connections')->value('secret_encrypted');
        $rawBody = DB::table('lifeos_outbox')->value('body_encrypted');

        $this->assertNotSame($secret, $rawSecret);
        $this->assertStringNotContainsString('whsec_test_', $rawSecret);
        $this->assertSame($secret, Crypt::decryptString($rawSecret));
        $this->assertStringNotContainsString('Sensitive title', $rawBody);
        $this->assertSame($body, Crypt::decryptString($rawBody));

        $this->assertSame($secret, Connection::first()->secret_encrypted);
        $this->assertArrayNotHasKey('secret_encrypted', Connection::first()->toArray());
        $this->assertArrayNotHasKey('body_encrypted', OutboxEvent::first()->toArray());

        $chain['stream']->update(['lease_token' => '11111111-2222-4333-8444-555555555555', 'lease_until' => now(), 'leased_generation' => 1]);
        $this->assertArrayNotHasKey('lease_token', $chain['stream']->fresh()->toArray());
    }

    /**
     * Least privilege: every LifeOS model is totally guarded, so any mass assignment (fill,
     * create, update with an array) is refused outright instead of being silently filtered.
     */
    public function test_no_lifeos_model_accepts_mass_assignment(): void
    {
        Model::reguard();

        $samples = [
            Connection::class => [
                'user_id' => 5, 'public_id' => 'x', 'secret_encrypted' => 'x', 'owner_ref' => self::OWNER_REF,
                'status' => 'active', 'generation' => 9, 'circuit_state' => 'open', 'consecutive_failures' => 3,
                'title_mode' => 'generic', 'verified_at' => now(),
            ],
            TicketState::class => ['ticket_id' => 1, 'version' => 9, 'closed_status' => 'resolved', 'sync_required' => true],
            AssignmentCycle::class => ['assignment_id' => 'a', 'assignee_user_id' => 1, 'started_version' => 1, 'ended_at' => now()],
            DeliveryStream::class => [
                'required_version' => 9, 'confirmed_version' => 9, 'lease_token' => 'x', 'blocked_at' => now(),
                'sync_required' => true, 'next_due_at' => now(),
            ],
            OutboxEvent::class => [
                'event_id' => 'e', 'version' => 7, 'connection_generation' => 3, 'body_encrypted' => 'b',
                'status' => 'confirmed', 'attempts' => 4, 'claim_token' => 't', 'next_attempt_at' => now(),
                'error_code' => 'x', 'origin' => 'live',
            ],
        ];

        foreach ($samples as $class => $attributes) {
            $model = new $class;
            $this->assertSame([], $model->getFillable(), $class);
            $this->assertSame(['*'], $model->getGuarded(), $class);
            $this->assertTrue($model->totallyGuarded(), $class);

            foreach ($attributes as $key => $value) {
                try {
                    (new $class)->fill([$key => $value]);
                    $this->fail("{$class}::{$key} was mass-assignable");
                } catch (MassAssignmentException) {
                    $this->addToAssertionCount(1);
                }
            }
        }

        // Nothing reached the database through create()/update() either.
        $chain = $this->withUnguardedFixtures(fn () => $this->seedFullChain());
        try {
            $chain['event']->update(['status' => 'confirmed']);
            $this->fail('update() with an array was accepted');
        } catch (MassAssignmentException) {
            $this->assertSame(OutboxStatus::Pending, $chain['event']->fresh()->status);
        }
        try {
            $chain['connection']->update(['generation' => 99]);
            $this->fail('update() with an array was accepted');
        } catch (MassAssignmentException) {
            $this->assertSame(1, $chain['connection']->fresh()->generation);
        }

        // The explicit internal path (forceFill) still works for integration code.
        $chain['event']->forceFill(['attempts' => 1])->save();
        $this->assertSame(1, $chain['event']->fresh()->attempts);
    }

    /**
     * Full guarding must not get in the way of the write paths E2 will use: explicit forceFill /
     * forceCreate (also through relations), atomic conditional UPDATEs, increment and
     * insertOrIgnore. Only array mass assignment from untrusted input is blocked.
     */
    public function test_internal_write_paths_still_work_under_full_guard(): void
    {
        $chain = $this->withUnguardedFixtures(fn () => $this->seedFullChain());
        Model::reguard();

        // insertOrIgnore: idempotent creation of the ticket-state row.
        $ticket = $this->withUnguardedFixtures(fn () => $this->lifeosTicket());
        $this->assertSame(1, TicketState::query()->insertOrIgnore(['ticket_id' => $ticket->id, 'version' => 0, 'last_cycle_number' => 0, 'sync_required' => false, 'created_at' => now(), 'updated_at' => now()]));
        $this->assertSame(0, TicketState::query()->insertOrIgnore(['ticket_id' => $ticket->id, 'version' => 0, 'last_cycle_number' => 0, 'sync_required' => false, 'created_at' => now(), 'updated_at' => now()]));

        // Atomic conditional version allocation: succeeds once for the version that was read.
        $state = $chain['state'];
        $allocate = fn (int $read) => TicketState::query()->whereKey($state->id)->where('version', $read)
            ->update(['version' => DB::raw('version + 1')]);
        $this->assertSame(1, $allocate(1));
        $this->assertSame(0, $allocate(1), 'a stale read must not allocate again');
        $this->assertSame(2, $state->fresh()->version);

        // Conditional generation bump and increment.
        $this->assertSame(1, Connection::query()->whereKey($chain['connection']->id)->where('generation', 1)
            ->update(['generation' => DB::raw('generation + 1')]));
        $chain['connection']->increment('consecutive_failures');
        $this->assertSame(2, $chain['connection']->fresh()->generation);
        $this->assertSame(1, $chain['connection']->fresh()->consecutive_failures);

        // forceCreate (directly and through a relation) and forceFill.
        $other = $this->withUnguardedFixtures(fn () => $this->lifeosTicket());
        $stream = $chain['connection']->streams()->forceCreate(['ticket_id' => $other->id]);
        $this->assertSame($chain['connection']->id, $stream->connection_id);
        $stream->forceFill(['required_version' => 3, 'next_due_at' => now()])->save();
        $this->assertSame(3, $stream->fresh()->required_version);

        // Whereas the convenience helpers that mass-assign are refused under the guard.
        $this->expectException(MassAssignmentException::class);
        $chain['connection']->streams()->firstOrCreate(['ticket_id' => $ticket->id]);
    }

    // ── connection identity ────────────────────────────────────────────────

    public function test_connection_stores_generation_owner_ref_and_defaults(): void
    {
        $connection = $this->lifeosConnection(User::factory()->create())->fresh();

        $this->assertSame(1, $connection->generation);
        $this->assertSame(self::OWNER_REF, $connection->owner_ref);
        $this->assertSame('default', $connection->account_key);
        $this->assertSame(ConnectionStatus::Active, $connection->status);
        $this->assertSame(2, $connection->schema_version);

        $connection->increment('generation');
        $this->assertSame(2, $connection->fresh()->generation);
    }

    public function test_one_live_connection_per_user_and_account_but_history_is_kept(): void
    {
        $user = User::factory()->create();
        $first = $this->lifeosConnection($user);

        $this->assertRejected(fn () => $this->lifeosConnection($user), 'second live connection');

        // A different account_key is a different identity.
        $this->lifeosConnection($user, ['account_key' => 'work']);

        // Disconnecting frees the slot; several disconnected rows may coexist.
        $first->update(['status' => 'disconnected', 'disconnected_at' => now(), 'secret_encrypted' => null]);
        $second = $this->lifeosConnection($user);
        $second->update(['status' => 'disconnected', 'disconnected_at' => now(), 'secret_encrypted' => null]);
        $this->lifeosConnection($user, ['status' => 'pending', 'verified_at' => null]);

        $this->assertSame(3, Connection::where('user_id', $user->id)->where('account_key', 'default')->count());
        $this->assertSame(1, Connection::where('user_id', $user->id)->where('account_key', 'default')->where('status', '!=', 'disconnected')->count());
    }

    // ── ticket state / cycles ──────────────────────────────────────────────

    public function test_one_state_row_per_ticket_and_closed_fields(): void
    {
        $ticket = $this->lifeosTicket();
        TicketState::create(['ticket_id' => $ticket->id]);
        $this->assertRejected(fn () => TicketState::create(['ticket_id' => $ticket->id]), 'duplicate ticket state');

        $state = TicketState::where('ticket_id', $ticket->id)->first();
        $this->assertSame(0, $state->version);
        $state->update(['version' => TicketState::MAX_VERSION, 'closed_at' => now(), 'closed_status' => 'resolved']);
        $this->assertSame(TicketState::MAX_VERSION, $state->fresh()->version);
        $this->assertSame('resolved', $state->fresh()->closed_status->value);
    }

    public function test_assignment_ids_are_unique_and_one_open_cycle_per_ticket(): void
    {
        $ticket = $this->lifeosTicket();
        [$a, $b] = [User::factory()->create(), User::factory()->create()];
        $first = $this->lifeosCycle($ticket, $a, 1);

        $this->assertRejected(fn () => $this->lifeosCycle($ticket, $b, 2), 'second open cycle');
        $this->assertRejected(fn () => $this->lifeosCycle($this->lifeosTicket(), $b, 1, ['assignment_id' => $first->assignment_id]), 'reused assignment_id');
        $this->assertRejected(fn () => $this->lifeosCycle($ticket, $b, 1, ['assignment_id' => 'other', 'ended_at' => now(), 'ended_version' => 3, 'end_reason' => 'x']), 'duplicate cycle number');

        $first->update(['ended_at' => now(), 'ended_version' => 2, 'end_reason' => 'reassigned']);
        $this->lifeosCycle($ticket, $b, 2, ['started_version' => 3]);

        $this->assertSame(2, AssignmentCycle::where('ticket_id', $ticket->id)->count());
        $this->assertSame(1, AssignmentCycle::where('ticket_id', $ticket->id)->whereNull('ended_at')->count());
    }

    // ── streams / outbox ───────────────────────────────────────────────────

    public function test_stream_is_unique_per_connection_and_ticket(): void
    {
        $chain = $this->seedFullChain();
        $this->assertRejected(fn () => $this->lifeosStream($chain['connection'], $chain['ticket']), 'duplicate stream');

        // Another connection (new identity) gets its own fresh stream for the same ticket.
        $chain['connection']->update(['status' => 'disconnected', 'disconnected_at' => now(), 'secret_encrypted' => null]);
        $fresh = $this->lifeosConnection($chain['assignee'], ['owner_ref' => 'own_bbbbbbbbbbbbbbbbbbbbbbbbbb']);
        $stream = $this->lifeosStream($fresh, $chain['ticket'])->fresh();

        $this->assertSame(0, $stream->required_version);
        $this->assertSame(0, $stream->confirmed_version);
        $this->assertFalse($stream->sync_required);
        $this->assertFalse($stream->isBlocked());
    }

    public function test_outbox_event_id_and_stream_version_are_unique(): void
    {
        $chain = $this->seedFullChain();

        $this->assertRejected(fn () => $this->lifeosOutbox($chain['stream'], 2, ['event_id' => $chain['event']->event_id]), 'duplicate event_id');
        $this->assertRejected(fn () => $this->lifeosOutbox($chain['stream'], 1), 'duplicate version on stream');

        $next = $this->lifeosOutbox($chain['stream'], 2)->fresh();
        $this->assertSame(OutboxStatus::Pending, $next->status);
        $this->assertSame(0, $next->attempts);
        $this->assertSame(1, $next->connection_generation);
    }

    public function test_blocking_lease_and_claim_fields_round_trip(): void
    {
        $chain = $this->seedFullChain();
        $chain['stream']->update([
            'blocked_at' => now(), 'blocked_error_code' => 'schema_unsupported',
            'blocked_content_sha256' => str_repeat('a', 64),
            'lease_token' => '11111111-2222-4333-8444-555555555555', 'lease_until' => now()->addMinute(), 'leased_generation' => 1,
            'sync_required' => true, 'sync_reason' => 'reconnect', 'sync_required_at' => now(),
        ]);
        $chain['event']->update([
            'status' => 'sending', 'claim_token' => '66666666-7777-4888-8999-000000000000', 'claimed_until' => now()->addMinute(),
        ]);

        $stream = $chain['stream']->fresh();
        $this->assertTrue($stream->isBlocked());
        $this->assertSame(str_repeat('a', 64), $stream->blocked_content_sha256);
        $this->assertSame(1, $stream->leased_generation);
        $this->assertTrue($stream->sync_required);
        $this->assertSame(OutboxStatus::Sending, $chain['event']->fresh()->status);
        $this->assertNotNull($chain['event']->fresh()->claimed_until);
    }

    public function test_relations_link_the_five_tables(): void
    {
        $chain = $this->seedFullChain();
        $event = OutboxEvent::first();

        $this->assertTrue($event->stream->is($chain['stream']));
        $this->assertTrue($event->lifeosConnection->is($chain['connection']));
        $this->assertTrue($event->cycle->is($chain['cycle']));
        $this->assertTrue($event->ticket->is($chain['ticket']));
        $this->assertTrue($chain['stream']->lifeosConnection->user->is($chain['assignee']));
        $this->assertTrue($chain['cycle']->assignee->is($chain['assignee']));
        $this->assertCount(1, $chain['connection']->streams);
        $this->assertCount(1, $chain['state']->cycles);
        $this->assertCount(1, DeliveryStream::first()->outboxEvents);
    }

    // ── deletion ───────────────────────────────────────────────────────────

    public function test_soft_deleting_a_user_or_ticket_keeps_every_row(): void
    {
        $chain = $this->seedFullChain();
        $chain['assignee']->delete();
        $chain['ticket']->delete();

        foreach (self::TABLES as $table) {
            $this->assertSame(1, DB::table($table)->count(), $table);
        }
    }

    public function test_hard_deleting_the_assignee_removes_their_delivery_data_but_keeps_ticket_history(): void
    {
        $chain = $this->seedFullChain();
        $chain['assignee']->forceDelete();

        $this->assertSame(0, Connection::count());
        $this->assertSame(0, DeliveryStream::count());
        $this->assertSame(0, OutboxEvent::count());

        $cycle = AssignmentCycle::first();
        $this->assertNotNull($cycle);
        $this->assertNull($cycle->assignee_user_id);
        $this->assertSame($chain['cycle']->assignment_id, $cycle->assignment_id);
        $this->assertSame(1, TicketState::first()->version);

        // The kept assignment_id still blocks reuse.
        $this->assertRejected(fn () => $this->lifeosCycle($this->lifeosTicket(), null, 1, ['assignment_id' => $cycle->assignment_id]), 'reused assignment_id after delete');
    }

    public function test_disconnect_is_an_update_that_keeps_streams_and_outbox(): void
    {
        $chain = $this->seedFullChain();
        $chain['connection']->update([
            'status' => 'disconnected', 'disconnected_at' => now(), 'secret_encrypted' => null,
        ]);
        $chain['event']->update(['status' => 'abandoned', 'abandoned_at' => now()]);

        $this->assertNull($chain['connection']->fresh()->secret_encrypted);
        $this->assertSame(1, DeliveryStream::count());
        $this->assertSame(OutboxStatus::Abandoned, OutboxEvent::first()->status);
    }

    // ── no effect on the existing ticket system ────────────────────────────

    public function test_ticket_lifecycle_writes_nothing_and_sends_nothing(): void
    {
        Http::preventStrayRequests();

        $ticket = $this->lifeosTicket();
        $assignee = User::factory()->create();
        // Fully enabled for everyone involved: a future capture hook would have to fire here.
        config(['lifeos.enabled' => true, 'lifeos.allowed_user_ids' => [$assignee->id, $ticket->created_by_id]]);
        $ticket->update(['assigned_to_id' => $assignee->id, 'status' => 'ASSIGNED']);
        $ticket->update(['status' => 'IN_PROGRESS', 'accepted_at' => now()]);
        $ticket->update(['status' => 'RESOLVED', 'resolved_at' => now()]);

        foreach (self::TABLES as $table) {
            $this->assertSame(0, DB::table($table)->count(), $table);
        }
    }

    public function test_no_listeners_or_observers_are_registered_for_the_integration(): void
    {
        foreach (array_keys(Event::getRawListeners()) as $event) {
            $this->assertStringNotContainsString('LifeOs', $event);
        }
        foreach (Event::getRawListeners() as $listeners) {
            foreach ($listeners as $listener) {
                if (is_string($listener)) {
                    $this->assertStringNotContainsString('LifeOs', $listener);
                }
            }
        }
    }
}
