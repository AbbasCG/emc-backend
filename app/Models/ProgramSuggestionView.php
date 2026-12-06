<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One row per (workshop, user): the signed-in user saw this workshop suggested on their own dashboard (first / last time, how often).
 * Product measurement only; the admin reads aggregates (ProgramSuggestionImpactService), never a per-user list.
 */
class ProgramSuggestionView extends Model
{
    protected $table = 'program_suggestion_views';

    protected $fillable = ['course_id', 'user_id', 'first_seen_at', 'last_seen_at', 'times'];

    protected function casts(): array
    {
        return ['first_seen_at' => 'datetime', 'last_seen_at' => 'datetime', 'times' => 'integer'];
    }
}
