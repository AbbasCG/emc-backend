<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One invitation of a NEW instructor to a draft course (see the migration for the column semantics). Never holds the token itself, only
 * the hash of the current one; `open_course_id` / `open_email` are non-null exactly while the row is open (pending or needs_review).
 *
 * @property int $id
 * @property int $course_id
 * @property string $email
 * @property string $token_hash
 * @property string $state
 */
class InstructorCourseInvitation extends Model
{
    public const PENDING = 'pending';

    public const COMPLETED = 'completed';

    public const CANCELLED = 'cancelled';

    public const NEEDS_REVIEW = 'needs_review';

    protected $guarded = [];

    protected $casts = [
        'expires_at'   => 'datetime',
        'completed_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'last_sent_at' => 'datetime',
    ];

    /** The token and its hash never leave the server in a response or a log. */
    protected $hidden = ['token_hash'];

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class)->withTrashed();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function instructor(): BelongsTo
    {
        return $this->belongsTo(Instructor::class);
    }

    /** Pending or under review: still holds its course and its email. */
    public function isOpen(): bool
    {
        return in_array($this->state, [self::PENDING, self::NEEDS_REVIEW], true);
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /** What the screens show: a pending row past its expiry is «expired». */
    public function displayState(): string
    {
        return $this->state === self::PENDING && $this->isExpired() ? 'expired' : $this->state;
    }
}
