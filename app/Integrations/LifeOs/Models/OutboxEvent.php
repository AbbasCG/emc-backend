<?php

namespace App\Integrations\LifeOs\Models;

use App\Integrations\LifeOs\Enums\AssignmentStatus;
use App\Integrations\LifeOs\Enums\EventOrigin;
use App\Integrations\LifeOs\Enums\EventReason;
use App\Integrations\LifeOs\Enums\OutboxStatus;
use App\Models\Ticket;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Transactional outbox row: the exact body to sign and send, encrypted at rest, stamped with the
 * connection generation it was written under. Body and claim token are never serialized.
 */
class OutboxEvent extends Model
{
    protected $table = 'lifeos_outbox';

    protected $fillable = [
        'stream_id', 'connection_id', 'connection_generation', 'ticket_id', 'assignment_cycle_id',
        'event_id', 'version', 'event_type', 'assignment_status', 'reason', 'origin',
        'body_encrypted', 'body_sha256', 'body_bytes', 'content_sha256',
        'status', 'attempts', 'next_attempt_at', 'first_attempt_at', 'last_attempt_at',
        'claim_token', 'claimed_until', 'last_http_status', 'error_code', 'applied_version',
        'accepted_at', 'confirmed_at', 'next_status_check_at', 'dead_at', 'superseded_at',
        'abandoned_at', 'body_purged_at',
    ];

    protected $hidden = ['body_encrypted', 'claim_token'];

    protected $attributes = [
        'event_type' => 'ticket.sync',
        'origin' => 'live',
        'status' => 'pending',
        'attempts' => 0,
    ];

    protected function casts(): array
    {
        return [
            'body_encrypted' => 'encrypted',
            'status' => OutboxStatus::class,
            'assignment_status' => AssignmentStatus::class,
            'reason' => EventReason::class,
            'origin' => EventOrigin::class,
            'connection_generation' => 'integer',
            'version' => 'integer',
            'body_bytes' => 'integer',
            'attempts' => 'integer',
            'last_http_status' => 'integer',
            'applied_version' => 'integer',
            'next_attempt_at' => 'datetime',
            'first_attempt_at' => 'datetime',
            'last_attempt_at' => 'datetime',
            'claimed_until' => 'datetime',
            'accepted_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'next_status_check_at' => 'datetime',
            'dead_at' => 'datetime',
            'superseded_at' => 'datetime',
            'abandoned_at' => 'datetime',
            'body_purged_at' => 'datetime',
        ];
    }

    public function stream(): BelongsTo
    {
        return $this->belongsTo(DeliveryStream::class, 'stream_id');
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(Connection::class, 'connection_id');
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function cycle(): BelongsTo
    {
        return $this->belongsTo(AssignmentCycle::class, 'assignment_cycle_id');
    }
}
