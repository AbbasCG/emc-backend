<?php

namespace Tests\Feature\LifeOs\Concerns;

use App\Integrations\LifeOs\Models\AssignmentCycle;
use App\Integrations\LifeOs\Models\Connection;
use App\Integrations\LifeOs\Models\DeliveryStream;
use App\Integrations\LifeOs\Models\OutboxEvent;
use App\Integrations\LifeOs\Models\TicketState;
use App\Models\Department;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

trait BuildsLifeOsFixtures
{
    protected const OWNER_REF = 'own_abcdefghijklmnopqrstuvwxyz';

    /** Fixtures write control fields directly (they are not mass-assignable in app code). */
    protected function setUpBuildsLifeOsFixtures(): void
    {
        Model::unguard();
    }

    protected function tearDownBuildsLifeOsFixtures(): void
    {
        Model::reguard();
    }

    /** Runs fixture code unguarded, then restores the previous guard state. */
    protected function withUnguardedFixtures(callable $callback): mixed
    {
        return Model::unguarded($callback);
    }

    protected function lifeosTicket(array $over = []): Ticket
    {
        $creator = User::factory()->create();
        $dept = Department::create([
            'name' => 'Dept '.Str::random(5), 'name_ar' => 'إدارة', 'slug' => 'dept-'.Str::random(8),
        ]);

        return Ticket::create(array_merge([
            'ticket_number' => 'EMC-TCK-'.Str::random(8),
            'title' => 'Replace the meeting-room display',
            'description' => 'desc',
            'ticket_category' => 'OLD_ISSUE', 'priority' => 'HIGH',
            'department_id' => $dept->id,
            'created_by_id' => $creator->id, 'created_by_name' => $creator->name,
            'status' => 'PENDING_APPROVAL',
        ], $over));
    }

    protected function lifeosConnection(User $user, array $over = []): Connection
    {
        return Connection::create(array_merge([
            'user_id' => $user->id,
            'lifeos_host' => 'life.softbuild.nl',
            'public_id' => (string) Str::uuid(),
            'secret_encrypted' => 'whsec_test_'.Str::random(32),
            'owner_ref' => self::OWNER_REF,
            'status' => 'active',
            'verified_at' => now(),
        ], $over));
    }

    protected function lifeosCycle(Ticket $ticket, ?User $assignee, int $number = 1, array $over = []): AssignmentCycle
    {
        return AssignmentCycle::create(array_merge([
            'ticket_id' => $ticket->id,
            'cycle_number' => $number,
            'assignment_id' => "emc-asg-{$ticket->id}-{$number}",
            'assignee_user_id' => $assignee?->id,
            'started_at' => now(),
            'started_version' => $number,
        ], $over));
    }

    protected function lifeosStream(Connection $connection, Ticket $ticket, ?AssignmentCycle $cycle = null, array $over = []): DeliveryStream
    {
        return DeliveryStream::create(array_merge([
            'connection_id' => $connection->id,
            'ticket_id' => $ticket->id,
            'assignment_cycle_id' => $cycle?->id,
        ], $over));
    }

    protected function lifeosOutbox(DeliveryStream $stream, int $version, array $over = []): OutboxEvent
    {
        return OutboxEvent::create(array_merge([
            'stream_id' => $stream->id,
            'connection_id' => $stream->connection_id,
            'connection_generation' => 1,
            'ticket_id' => $stream->ticket_id,
            'assignment_cycle_id' => $stream->assignment_cycle_id,
            'event_id' => 'evt_'.Str::lower((string) Str::ulid()),
            'version' => $version,
            'assignment_status' => 'active',
            'reason' => 'assigned',
            'body_encrypted' => '{"schema_version":2,"ticket":{"title":"Sensitive title"}}',
            'body_sha256' => hash('sha256', 'body'.$version),
            'body_bytes' => 60,
            'content_sha256' => hash('sha256', 'content'),
        ], $over));
    }

    protected function seedFullChain(): array
    {
        $assignee = User::factory()->create();
        $ticket = $this->lifeosTicket();
        $state = TicketState::create(['ticket_id' => $ticket->id, 'version' => 1, 'last_cycle_number' => 1]);
        $connection = $this->lifeosConnection($assignee);
        $cycle = $this->lifeosCycle($ticket, $assignee);
        $stream = $this->lifeosStream($connection, $ticket, $cycle, ['required_version' => 1]);
        $event = $this->lifeosOutbox($stream, 1);

        return compact('assignee', 'ticket', 'state', 'connection', 'cycle', 'stream', 'event');
    }
}
