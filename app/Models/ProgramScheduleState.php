<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The last CONFIRMED schedule of a program (one row per course). Confirmed iff `confirmed_at` is not null. */
class ProgramScheduleState extends Model
{
    protected $table = 'program_schedule_states';

    protected $fillable = [
        'course_id', 'confirmed_at', 'instructor_id', 'instructor_user_id', 'schedule_hash', 'snapshot', 'last_cause',
    ];

    protected function casts(): array
    {
        return ['confirmed_at' => 'datetime', 'snapshot' => 'array'];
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
