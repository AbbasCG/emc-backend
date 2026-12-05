<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The last CONFIRMED schedule of a program (one row per course). Confirmed iff `confirmed_at` is not null.
 *
 * `announced_*` is what the instructor / registrants were LAST TOLD (kept apart from `confirmed_at`: unpublishing never wipes it, and a
 * re-confirmation is diffed against it); `announced_version` is part of every confirm / update dedupe key.
 */
class ProgramScheduleState extends Model
{
    protected $table = 'program_schedule_states';

    protected $fillable = [
        'course_id', 'confirmed_at', 'instructor_id', 'instructor_user_id', 'schedule_hash', 'snapshot', 'last_cause',
        'announced_version', 'announced_hash', 'announced_snapshot', 'announced_instructor_user_id', 'announced_at', 'pending_cause',
    ];

    protected function casts(): array
    {
        return ['confirmed_at' => 'datetime', 'snapshot' => 'array', 'announced_snapshot' => 'array', 'announced_at' => 'datetime', 'announced_version' => 'integer'];
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function isConfirmed(): bool
    {
        return $this->confirmed_at !== null;
    }
}
