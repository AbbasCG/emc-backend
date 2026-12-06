<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * ONE evaluation invitation per participant per program. Only the SHA-256 of the emailed token is stored; `questions_snapshot` is the
 * frozen copy of the questions asked for THIS program.
 */
class ProgramEvaluationInvitation extends Model
{
    protected $table = 'program_evaluation_invitations';

    protected $fillable = ['course_id', 'user_id', 'template_id', 'questions_snapshot', 'token_hash', 'sent_at', 'expires_at', 'answered_at', 'mail_withheld_at', 'mail_withheld_reason', 'mail_round'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'questions_snapshot' => 'array',
            'sent_at'            => 'datetime',
            'expires_at'         => 'datetime',
            'answered_at'        => 'datetime',
            'mail_withheld_at'   => 'datetime',
            'mail_round'         => 'integer',
        ];
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(ProgramEvaluationTemplate::class, 'template_id');
    }

    public function response(): HasOne
    {
        return $this->hasOne(ProgramEvaluationResponse::class, 'invitation_id');
    }
}
