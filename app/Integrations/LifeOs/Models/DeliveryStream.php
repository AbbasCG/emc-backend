<?php

namespace App\Integrations\LifeOs\Models;

use App\Models\Ticket;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Delivery state of one ticket towards one connection: versions, durable sync flag, R1 blocking
 * and the single-worker lease. The lease token is never serialized.
 */
class DeliveryStream extends Model
{
    protected $table = 'lifeos_delivery_streams';

    protected $fillable = [
        'connection_id', 'ticket_id', 'assignment_cycle_id',
        'required_version', 'confirmed_version', 'last_accepted_version', 'ended_at_version',
        'sync_required', 'sync_reason', 'sync_required_at', 'last_sync_at', 'last_auto_sync_at',
        'blocked_at', 'blocked_error_code', 'blocked_content_sha256', 'last_snapshot_sha256',
        'lease_token', 'lease_until', 'leased_generation', 'next_due_at',
    ];

    protected $hidden = ['lease_token'];

    protected $attributes = [
        'required_version' => 0,
        'confirmed_version' => 0,
        'last_accepted_version' => 0,
        'sync_required' => false,
    ];

    protected function casts(): array
    {
        return [
            'required_version' => 'integer',
            'confirmed_version' => 'integer',
            'last_accepted_version' => 'integer',
            'ended_at_version' => 'integer',
            'leased_generation' => 'integer',
            'sync_required' => 'boolean',
            'sync_required_at' => 'datetime',
            'last_sync_at' => 'datetime',
            'last_auto_sync_at' => 'datetime',
            'blocked_at' => 'datetime',
            'lease_until' => 'datetime',
            'next_due_at' => 'datetime',
        ];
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

    public function outboxEvents(): HasMany
    {
        return $this->hasMany(OutboxEvent::class, 'stream_id');
    }

    public function isBlocked(): bool
    {
        return $this->blocked_at !== null;
    }
}
