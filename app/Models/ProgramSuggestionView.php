<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One row per (workshop, user): the signed-in user saw this workshop suggested on their own dashboard (first / last time, how often),
 * and (round 8) clicked one of its actions (engaged_at / engaged_cta / engagements). A row created by a click alone has times = 0.
 * Product measurement only; the admin reads aggregates (ProgramSuggestionImpactService), never a per-user list.
 */
class ProgramSuggestionView extends Model
{
    protected $table = 'program_suggestion_views';

    /** The actions a suggestion card offers (ProgramDashboardService::eligibleItem `cta`) that are recorded as a click. */
    public const ENGAGE_CTAS = ['register_and_join', 'details_and_register', 'pay', 'pending'];

    protected $fillable = ['course_id', 'user_id', 'first_seen_at', 'last_seen_at', 'times', 'engaged_at', 'engaged_cta', 'engagements'];

    protected function casts(): array
    {
        return [
            'first_seen_at' => 'datetime', 'last_seen_at' => 'datetime', 'times' => 'integer',
            'engaged_at'    => 'datetime', 'engagements' => 'integer',
        ];
    }
}
