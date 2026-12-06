<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row of the exactly-once ledger of program mail: inserted BEFORE anything is sent (UNIQUE dedupe_key), and only the request that
 * created the row dispatches the mail.
 */
class ProgramNotification extends Model
{
    public const PENDING = 'pending';
    public const QUEUED  = 'queued';
    public const SENT    = 'sent';
    public const FAILED  = 'failed';
    public const SKIPPED = 'skipped';

    protected $table = 'program_notifications';

    protected $fillable = [
        'course_id', 'occurrence_id', 'type', 'recipient_user_id', 'recipient_email', 'dedupe_key', 'schedule_hash',
        'payload', 'status', 'attempts', 'notification_log_id', 'error', 'sent_at',
    ];

    protected function casts(): array
    {
        return ['payload' => 'array', 'sent_at' => 'datetime'];
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function occurrence(): BelongsTo
    {
        return $this->belongsTo(ProgramOccurrence::class, 'occurrence_id');
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_user_id');
    }
}
