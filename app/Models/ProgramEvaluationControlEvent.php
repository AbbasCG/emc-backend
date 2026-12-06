<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Append-only history of a program's evaluation control (actor null = the system). */
class ProgramEvaluationControlEvent extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'program_evaluation_control_events';

    protected $fillable = ['course_id', 'action', 'from_status', 'to_status', 'old_validity', 'new_validity', 'actor_id', 'created_at'];

    protected function casts(): array
    {
        return ['old_validity' => 'array', 'new_validity' => 'array', 'created_at' => 'datetime'];
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
