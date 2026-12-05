<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The single answer of an evaluation invitation. */
class ProgramEvaluationResponse extends Model
{
    protected $table = 'program_evaluation_responses';

    protected $fillable = ['invitation_id', 'answers', 'submitted_at'];

    protected function casts(): array
    {
        return ['answers' => 'array', 'submitted_at' => 'datetime'];
    }

    public function invitation(): BelongsTo
    {
        return $this->belongsTo(ProgramEvaluationInvitation::class, 'invitation_id');
    }
}
