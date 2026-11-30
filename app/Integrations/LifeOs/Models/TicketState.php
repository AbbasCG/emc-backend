<?php

namespace App\Integrations\LifeOs\Models;

use App\Integrations\LifeOs\Enums\ClosedStatus;
use App\Models\Ticket;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Ticket-level integration state. `version` is the last version allocated for the ticket: it is
 * never reset and never reused, whoever the assignee or connection is.
 */
class TicketState extends Model
{
    public const MAX_VERSION = 9007199254740991; // 2^53 − 1

    protected $table = 'lifeos_ticket_states';

    /**
     * Least privilege: NOTHING is mass-assignable. Identity, counters, tokens, state and
     * bookkeeping change only through explicit internal methods (added from E2) that use
     * forceFill / atomic conditional UPDATEs inside a transaction — never from request input.
     */
    protected $guarded = ['*'];

    protected $attributes = [
        'version' => 0,
        'last_cycle_number' => 0,
        'sync_required' => false,
    ];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'last_cycle_number' => 'integer',
            'closed_at' => 'datetime',
            'closed_status' => ClosedStatus::class,
            'sync_required' => 'boolean',
            'sync_required_at' => 'datetime',
        ];
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function cycles(): HasMany
    {
        return $this->hasMany(AssignmentCycle::class, 'ticket_id', 'ticket_id');
    }
}
