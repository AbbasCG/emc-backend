<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * EMC × LifeOS integration — phase E1 (database foundation only).
 *
 * Five tables, in three layers (EMC_INTEGRATION_V2_FINAL + the approved EMC design):
 *
 *   1. lifeos_connections       — connection identity: one EMC user + account_key + owner_ref.
 *                                  `generation` bumps on every identity/secret change so that
 *                                  work claimed under an older generation can never be sent.
 *   2. lifeos_ticket_states      — ticket-level state: the per-ticket `version` counter (never
 *      lifeos_assignment_cycles    reset, strictly increasing, ≤ 2^53−1), the terminal
 *                                  closed_at/closed_status, and the assignment cycles whose
 *                                  `assignment_id` is never reused. Recipients come from here,
 *                                  never from tickets.assigned_to_id.
 *   3. lifeos_delivery_streams  — per (connection, ticket) delivery: required/confirmed version,
 *      lifeos_outbox               durable sync_required, permanent-failure blocking (R1), the
 *                                  stream lease; and the transactional outbox (claim token,
 *                                  encrypted body, retry/confirmation bookkeeping).
 *
 * Nothing here touches the tickets table or any existing table: the only link is foreign keys
 * that REFERENCE tickets/users. Nothing reads or writes these tables yet (no observers, no
 * capture, no HTTP) — that starts in E2.
 *
 * DELETION: ticket-level rows (state, cycles) survive the deletion of a user, so a version is
 * never reused and an assignment_id never repeats (the assignee becomes NULL). Deleting a user
 * hard-removes only their own connection and, through it, its streams and outbox (which hold
 * their encrypted content). Disconnecting is NOT a delete: the row stays with status
 * `disconnected` and the secret wiped, so history and dedup keys remain.
 *
 * Uniqueness of "at most one live row" (one non-disconnected connection per user+account_key,
 * one open cycle per ticket) uses a generated marker column that is 1 for live rows and NULL
 * otherwise; NULLs never collide in a unique index on MySQL or SQLite, so the same rule holds
 * in production and in the SQLite test suite. CHECK constraints are added on MySQL only
 * (enforced from 8.0.16; production runs 8.0.46).
 *
 * CHECKs only bound single-row values: they cannot stop a version/generation from going DOWN or
 * two concurrent writers from allocating the same version. Monotonicity is guaranteed from E2 by
 * atomic conditional UPDATEs inside transactions (row lock on lifeos_ticket_states) and proven by
 * concurrency tests on real MySQL — see docs/architecture/lifeos-e1-database-foundation.md.
 *
 * Identifiers compared byte-for-byte by the contract (event_id, assignment_id, owner_ref,
 * public_id, tokens, hashes) are ascii_bin so that a case-insensitive collation can never make
 * two distinct ids collide or match.
 */
return new class extends Migration
{
    /** 2^53 − 1: the largest version the contract allows (JSON-safe integer). */
    private const MAX_VERSION = '9007199254740991';

    /** Tables created by THIS run of up(), in creation order (see cleanUpFailedUp). */
    private array $created = [];

    public function up(): void
    {
        $this->created = [];

        try {
            $this->createTables();

            if (DB::getDriverName() === 'mysql') {
                $this->addMysqlChecks();
            }
        } catch (Throwable $e) {
            $this->cleanUpFailedUp();

            throw $e;
        }
    }

    /**
     * MySQL DDL is NOT transactional: every CREATE TABLE / ALTER TABLE commits on its own, so a
     * failure half-way cannot be rolled back atomically. Instead this is a compensating cleanup:
     * it drops, in reverse order, exactly the tables this run created (never a pre-existing table
     * that merely has the same name), which also removes their indexes, foreign keys and CHECKs.
     * The migration is then not recorded, and a re-run starts from a clean slate.
     */
    private function cleanUpFailedUp(): void
    {
        Schema::disableForeignKeyConstraints();
        try {
            foreach (array_reverse($this->created) as $table) {
                Schema::dropIfExists($table);
            }
        } finally {
            Schema::enableForeignKeyConstraints();
            $this->created = [];
        }
    }

    /**
     * Registers the table BEFORE creating it: on MySQL Schema::create() runs CREATE TABLE and then
     * separate ALTER statements (indexes, foreign keys), so a failure can leave the table behind.
     * A table that already existed is never registered, so cleanup can never drop it.
     */
    private function create(string $table, Closure $definition): void
    {
        if (! Schema::hasTable($table)) {
            $this->created[] = $table;
        }

        Schema::create($table, $definition);
    }

    private function createTables(): void
    {
        $this->create('lifeos_connections', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $this->asciiBin($table->string('account_key', 64)->default('default'));
            $table->string('lifeos_host', 253);
            $this->asciiBin($table->char('public_id', 36));
            // HMAC secret. Encrypted at rest (APP_KEY); wiped (NULL) on disconnect.
            $table->text('secret_encrypted')->nullable();
            $this->asciiBin($table->char('owner_ref', 30)->nullable());
            $table->string('status', 20)->default('pending');
            $table->unsignedBigInteger('generation')->default(1);
            $table->string('title_mode', 10)->default('real');
            $table->unsignedSmallInteger('schema_version')->default(2);

            // Circuit breaker (per connection).
            $table->string('circuit_state', 10)->default('closed');
            $table->unsignedInteger('consecutive_failures')->default(0);
            $table->timestamp('circuit_opened_at')->nullable();
            $table->timestamp('circuit_retry_at')->nullable();
            $table->timestamp('last_failure_at')->nullable();
            $table->string('last_error_code', 64)->nullable();

            $table->timestamp('verified_at')->nullable();
            $table->timestamp('last_ping_at')->nullable();
            $table->timestamp('initial_sync_completed_at')->nullable();
            $table->timestamp('disconnected_at')->nullable();
            $table->string('disconnect_reason', 64)->nullable();
            $table->timestamps();

            // 1 while the connection is live, NULL once disconnected (see class doc).
            $table->unsignedTinyInteger('live_marker')
                ->storedAs("CASE WHEN status <> 'disconnected' THEN 1 ELSE NULL END")
                ->nullable();

            $table->unique(['user_id', 'account_key', 'live_marker'], 'lifeos_conn_one_live_per_account');
            $table->index('owner_ref', 'lifeos_conn_owner_ref_idx');
            $table->index(['status', 'circuit_state'], 'lifeos_conn_status_circuit_idx');
            $table->unique(['public_id', 'live_marker'], 'lifeos_conn_one_live_public_id');
        });

        $this->create('lifeos_ticket_states', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('ticket_id')->unique('lifeos_ts_ticket_unique')->constrained('tickets')->cascadeOnDelete();
            // Last version allocated for this ticket. Never reset; next event = version + 1.
            $table->unsignedBigInteger('version')->default(0);
            // Last assignment cycle number allocated for this ticket (never reused).
            $table->unsignedInteger('last_cycle_number')->default(0);
            // Terminal state as sent to LifeOS (resolved | unresolved | rejected); both or neither.
            $table->timestamp('closed_at')->nullable();
            $table->string('closed_status', 12)->nullable();
            // Ticket-level durable resync flag (e.g. a change that could not be captured safely).
            $table->boolean('sync_required')->default(false);
            $table->string('sync_reason', 64)->nullable();
            $table->timestamp('sync_required_at')->nullable();
            $table->timestamps();

            $table->index(['sync_required', 'sync_required_at'], 'lifeos_ts_sync_idx');
        });

        $this->create('lifeos_assignment_cycles', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('ticket_id')->constrained('tickets')->cascadeOnDelete();
            $table->unsignedInteger('cycle_number');
            $this->asciiBin($table->string('assignment_id', 120));
            // NULL after the assignee's user row is deleted; the cycle itself is kept.
            $table->foreignId('assignee_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at');
            $table->unsignedBigInteger('started_version');
            $table->timestamp('ended_at')->nullable();
            $table->unsignedBigInteger('ended_version')->nullable();
            $table->string('end_reason', 32)->nullable();
            $table->timestamps();

            // 1 while the cycle is open, NULL once ended: at most one open cycle per ticket.
            $table->unsignedTinyInteger('open_marker')
                ->storedAs('CASE WHEN ended_at IS NULL THEN 1 ELSE NULL END')
                ->nullable();

            $table->unique('assignment_id', 'lifeos_cycle_assignment_id_unique');
            $table->unique(['ticket_id', 'cycle_number'], 'lifeos_cycle_ticket_number_unique');
            $table->unique(['ticket_id', 'open_marker'], 'lifeos_cycle_one_open_per_ticket');
            $table->index(['assignee_user_id', 'ended_at'], 'lifeos_cycle_assignee_idx');
        });

        $this->create('lifeos_delivery_streams', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('connection_id')->constrained('lifeos_connections')->cascadeOnDelete();
            $table->foreignId('ticket_id')->constrained('tickets')->cascadeOnDelete();
            // The cycle this stream delivers for; NULL if that cycle row is ever removed.
            $table->foreignId('assignment_cycle_id')->nullable()->constrained('lifeos_assignment_cycles')->nullOnDelete();

            // Highest version that must reach LifeOS / highest version LifeOS confirmed applied.
            $table->unsignedBigInteger('required_version')->default(0);
            $table->unsignedBigInteger('confirmed_version')->default(0);
            $table->unsignedBigInteger('last_accepted_version')->default(0);
            // Version of the "ended" event for this recipient; after it, no content is sent again.
            $table->unsignedBigInteger('ended_at_version')->nullable();

            // Durable resync flag for this stream.
            $table->boolean('sync_required')->default(false);
            $table->string('sync_reason', 64)->nullable();
            $table->timestamp('sync_required_at')->nullable();
            $table->timestamp('last_sync_at')->nullable();
            $table->timestamp('last_auto_sync_at')->nullable();

            // R1 permanent-failure blocking: blocked until the content (hash excludes version) changes.
            $table->timestamp('blocked_at')->nullable();
            $table->string('blocked_error_code', 64)->nullable();
            $this->asciiBin($table->char('blocked_content_sha256', 64)->nullable());
            $this->asciiBin($table->char('last_snapshot_sha256', 64)->nullable());

            // Stream lease: one worker at a time, bound to the connection generation it read.
            $this->asciiBin($table->char('lease_token', 36)->nullable());
            $table->timestamp('lease_until')->nullable();
            $table->unsignedBigInteger('leased_generation')->nullable();
            $table->timestamp('next_due_at')->nullable();
            $table->timestamps();

            $table->unique(['connection_id', 'ticket_id'], 'lifeos_stream_conn_ticket_unique');
            // Target of the outbox composite FK: an outbox row can only name its own stream's connection and ticket.
            $table->unique(['id', 'connection_id', 'ticket_id'], 'lifeos_stream_identity_unique');
            $table->index(['ticket_id'], 'lifeos_stream_ticket_idx');
            $table->index(['lease_until'], 'lifeos_stream_lease_idx');
            $table->index(['next_due_at'], 'lifeos_stream_due_idx');
            $table->index(['sync_required', 'sync_required_at'], 'lifeos_stream_sync_idx');
        });

        $this->create('lifeos_outbox', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->unsignedBigInteger('stream_id');
            $table->foreignId('connection_id')->constrained('lifeos_connections')->cascadeOnDelete();
            // Generation of the connection when the row was written; a worker sends only if it
            // still equals lifeos_connections.generation.
            $table->unsignedBigInteger('connection_generation');
            $table->foreignId('ticket_id')->constrained('tickets')->cascadeOnDelete();
            $table->foreignId('assignment_cycle_id')->nullable()->constrained('lifeos_assignment_cycles')->nullOnDelete();

            $this->asciiBin($table->string('event_id', 120));
            $table->unsignedBigInteger('version');
            $table->string('event_type', 32)->default('ticket.sync');
            $table->string('assignment_status', 10);
            $table->string('reason', 16)->nullable();
            $table->string('origin', 16)->default('live');

            // Exact signed body, encrypted at rest; purged (NULL) after confirmation/expiry.
            $table->longText('body_encrypted')->nullable();
            $this->asciiBin($table->char('body_sha256', 64));
            $table->unsignedInteger('body_bytes');
            // Content hash excluding `version` (R1 blocking compares this).
            $this->asciiBin($table->char('content_sha256', 64));

            $table->string('status', 12)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('first_attempt_at')->nullable();
            $table->timestamp('last_attempt_at')->nullable();

            $this->asciiBin($table->char('claim_token', 36)->nullable());
            $table->timestamp('claimed_until')->nullable();

            $table->unsignedSmallInteger('last_http_status')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->unsignedBigInteger('applied_version')->nullable();

            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('next_status_check_at')->nullable();
            $table->timestamp('dead_at')->nullable();
            $table->timestamp('superseded_at')->nullable();
            $table->timestamp('abandoned_at')->nullable();
            $table->timestamp('body_purged_at')->nullable();
            $table->timestamps();

            // (stream_id, connection_id, ticket_id) must be the stream's own triple, so a row can never be
            // signed for, or sent to, a connection other than its stream's.
            $table->foreign(['stream_id', 'connection_id', 'ticket_id'], 'lifeos_outbox_stream_identity_fk')
                ->references(['id', 'connection_id', 'ticket_id'])->on('lifeos_delivery_streams')->cascadeOnDelete();

            $table->unique('event_id', 'lifeos_outbox_event_id_unique');
            $table->unique(['stream_id', 'version'], 'lifeos_outbox_stream_version_unique');
            $table->index(['status', 'next_attempt_at'], 'lifeos_outbox_due_idx');
            $table->index(['status', 'next_status_check_at'], 'lifeos_outbox_status_check_idx');
            $table->index(['status', 'claimed_until'], 'lifeos_outbox_claim_idx');
            $table->index(['connection_id', 'connection_generation', 'status'], 'lifeos_outbox_conn_gen_idx');
            $table->index(['ticket_id', 'version'], 'lifeos_outbox_ticket_version_idx');
            $table->index('created_at', 'lifeos_outbox_retention_idx');
        });

    }

    public function down(): void
    {
        Schema::dropIfExists('lifeos_outbox');
        Schema::dropIfExists('lifeos_delivery_streams');
        Schema::dropIfExists('lifeos_assignment_cycles');
        Schema::dropIfExists('lifeos_ticket_states');
        Schema::dropIfExists('lifeos_connections');
    }

    /** Byte-exact, case-sensitive identifiers on MySQL; ignored by SQLite. */
    private function asciiBin($column): void
    {
        if (DB::getDriverName() === 'mysql') {
            $column->charset('ascii')->collation('ascii_bin');
        }
    }

    /**
     * Database-level guards for invariants the contract makes absolute. Columns that carry a
     * foreign-key ON DELETE action are deliberately left out (MySQL forbids them in CHECKs).
     */
    private function addMysqlChecks(): void
    {
        $max = self::MAX_VERSION;

        $checks = [
            'lifeos_connections' => [
                'lifeos_conn_status_chk' => "status IN ('pending','active','paused','needs_attention','disconnected')",
                'lifeos_conn_title_mode_chk' => "title_mode IN ('real','generic')",
                'lifeos_conn_circuit_chk' => "circuit_state IN ('closed','open','half_open')",
                'lifeos_conn_generation_chk' => 'generation >= 1',
                'lifeos_conn_owner_ref_chk' => "owner_ref IS NULL OR REGEXP_LIKE(owner_ref, '^own_[a-z2-7]{26}$', 'c')",
                'lifeos_conn_public_id_chk' => "REGEXP_LIKE(public_id, '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$', 'c')",
                'lifeos_conn_disconnected_chk' => "status <> 'disconnected' OR (disconnected_at IS NOT NULL AND secret_encrypted IS NULL)",
                'lifeos_conn_account_key_chk' => "REGEXP_LIKE(account_key, '^[a-z0-9_-]{1,64}$', 'c')",
                'lifeos_conn_host_chk' => "REGEXP_LIKE(lifeos_host, '^[a-z0-9.-]{1,253}$', 'c')",
                'lifeos_conn_active_chk' => "status <> 'active' OR (secret_encrypted IS NOT NULL AND owner_ref IS NOT NULL AND verified_at IS NOT NULL)",
            ],
            'lifeos_ticket_states' => [
                'lifeos_ts_version_chk' => "version <= {$max}",
                'lifeos_ts_closed_pair_chk' => '(closed_at IS NULL) = (closed_status IS NULL)',
                'lifeos_ts_closed_status_chk' => "closed_status IS NULL OR closed_status IN ('resolved','unresolved','rejected')",
                'lifeos_ts_sync_chk' => 'sync_required = 0 OR sync_required_at IS NOT NULL',
            ],
            'lifeos_assignment_cycles' => [
                'lifeos_cycle_number_chk' => 'cycle_number >= 1',
                'lifeos_cycle_assignment_id_chk' => "REGEXP_LIKE(assignment_id, '^[A-Za-z0-9][A-Za-z0-9._:-]{0,119}$', 'c') AND assignment_id NOT LIKE 'v1:%'",
                'lifeos_cycle_started_version_chk' => "started_version BETWEEN 1 AND {$max}",
                'lifeos_cycle_end_pair_chk' => '(ended_at IS NULL) = (ended_version IS NULL) AND (ended_at IS NULL) = (end_reason IS NULL)',
                'lifeos_cycle_ended_version_chk' => "ended_version IS NULL OR (ended_version > started_version AND ended_version <= {$max})",
            ],
            'lifeos_delivery_streams' => [
                'lifeos_stream_versions_chk' => "confirmed_version <= required_version AND last_accepted_version <= required_version AND required_version <= {$max}",
                'lifeos_stream_ended_version_chk' => "ended_at_version IS NULL OR ended_at_version BETWEEN 1 AND {$max}",
                'lifeos_stream_lease_pair_chk' => '(lease_token IS NULL) = (lease_until IS NULL) AND (lease_token IS NULL) = (leased_generation IS NULL)',
                'lifeos_stream_block_chk' => '(blocked_at IS NULL) = (blocked_error_code IS NULL) AND (blocked_at IS NULL) = (blocked_content_sha256 IS NULL)',
                'lifeos_stream_sync_chk' => 'sync_required = 0 OR sync_required_at IS NOT NULL',
            ],
            'lifeos_outbox' => [
                'lifeos_outbox_version_chk' => "version BETWEEN 1 AND {$max}",
                'lifeos_outbox_generation_chk' => 'connection_generation >= 1',
                'lifeos_outbox_event_id_chk' => "REGEXP_LIKE(event_id, '^[A-Za-z0-9][A-Za-z0-9._:-]{0,119}$', 'c') AND event_id NOT LIKE 'v1:%'",
                'lifeos_outbox_status_chk' => "status IN ('pending','sending','retry_wait','accepted','confirmed','dead','superseded','abandoned')",
                'lifeos_outbox_assignment_status_chk' => "assignment_status IN ('active','ended')",
                'lifeos_outbox_reason_chk' => "reason IS NULL OR reason IN ('created','updated','assigned','unassigned','closed','reopened','resync')",
                'lifeos_outbox_origin_chk' => "origin IN ('live','initial_sync','reconnect','resync')",
                'lifeos_outbox_claim_pair_chk' => '(claim_token IS NULL) = (claimed_until IS NULL)',
                'lifeos_outbox_sending_chk' => "status <> 'sending' OR claim_token IS NOT NULL",
                'lifeos_outbox_hashes_chk' => "REGEXP_LIKE(body_sha256, '^[0-9a-f]{64}$', 'c') AND REGEXP_LIKE(content_sha256, '^[0-9a-f]{64}$', 'c')",
                'lifeos_outbox_body_purge_chk' => '(body_encrypted IS NULL) = (body_purged_at IS NOT NULL)',
                'lifeos_outbox_body_present_chk' => "status NOT IN ('pending','sending','retry_wait') OR body_encrypted IS NOT NULL",
                'lifeos_outbox_applied_chk' => "applied_version IS NULL OR applied_version BETWEEN 1 AND {$max}",
            ],
        ];

        foreach ($checks as $table => $constraints) {
            foreach ($constraints as $name => $expression) {
                DB::statement("ALTER TABLE `{$table}` ADD CONSTRAINT `{$name}` CHECK ({$expression})");
            }
        }
    }
};
