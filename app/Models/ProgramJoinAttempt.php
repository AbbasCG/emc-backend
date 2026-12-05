<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The participant pressed «انضمام» in the open window: ONE row per participant per meeting. Never changes attendance. */
class ProgramJoinAttempt extends Model
{
    protected $table = 'program_join_attempts';

    protected $fillable = ['occurrence_id', 'user_id', 'first_attempt_at', 'last_attempt_at', 'attempts_count'];

    protected function casts(): array
    {
        return ['first_attempt_at' => 'datetime', 'last_attempt_at' => 'datetime', 'attempts_count' => 'integer'];
    }

    public function occurrence(): BelongsTo
    {
        return $this->belongsTo(ProgramOccurrence::class, 'occurrence_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
