<?php

namespace App\Integrations\LifeOs\Models;

use App\Models\Ticket;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One assignment of a ticket to one person. `assignment_id` is unique forever; at most one open
 * cycle (ended_at NULL) per ticket. The cycle survives deletion of the assignee's user row.
 */
class AssignmentCycle extends Model
{
    protected $table = 'lifeos_assignment_cycles';

    /**
     * Least privilege: NOTHING is mass-assignable. Identity, counters, tokens, state and
     * bookkeeping change only through explicit internal methods (added from E2) that use
     * forceFill / atomic conditional UPDATEs inside a transaction — never from request input.
     */
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'cycle_number' => 'integer',
            'started_version' => 'integer',
            'ended_version' => 'integer',
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_user_id');
    }

    public function streams(): HasMany
    {
        return $this->hasMany(DeliveryStream::class, 'assignment_cycle_id');
    }

    public function isOpen(): bool
    {
        return $this->ended_at === null;
    }
}
