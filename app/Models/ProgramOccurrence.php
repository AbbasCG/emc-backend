<?php

namespace App\Models;

use App\Support\AmsterdamWallClock;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One MEETING of a program (a workshop has exactly one; a course has one per curriculum session). The single schedule truth of the
 * program journey: `starts_at` / `ends_at` are UTC instants, `schedule_timezone` is the wall-clock zone they were entered in.
 * Written only by ProgramOccurrenceService.
 */
class ProgramOccurrence extends Model
{
    public const STATUS_SCHEDULED = 'scheduled';
    public const STATUS_CANCELLED = 'cancelled';

    protected $table = 'program_occurrences';

    protected $fillable = [
        'course_id', 'code', 'sequence', 'title', 'course_session_id', 'lms_session_id',
        'starts_at', 'ends_at', 'schedule_timezone', 'status', 'revision',
    ];

    protected static function booted(): void
    {
        // the per-request link memo (ProgramLinks::occurrenceCodes) must never outlive a write of a meeting
        static::saved(fn () => \App\Support\ProgramLinks::forgetMemo());
        static::deleted(fn () => \App\Support\ProgramLinks::forgetMemo());
    }

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at'   => 'datetime',
            'sequence'  => 'integer',
            'revision'  => 'integer',
        ];
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function courseSession(): BelongsTo
    {
        return $this->belongsTo(CourseSession::class)->withTrashed();
    }

    public function joinAttempts(): HasMany
    {
        return $this->hasMany(ProgramJoinAttempt::class, 'occurrence_id');
    }

    public function attendances(): HasMany
    {
        return $this->hasMany(ProgramAttendance::class, 'occurrence_id');
    }

    public function attendanceSheet(): HasOne
    {
        return $this->hasOne(ProgramAttendanceSheet::class, 'occurrence_id');
    }

    public function isCancelled(): bool
    {
        return $this->status === self::STATUS_CANCELLED;
    }

    /** Both instants as ISO strings with the Amsterdam offset (what a screen shows when it has no better zone). */
    public function startsAtNl(): string
    {
        return AmsterdamWallClock::toLocal($this->starts_at)->toIso8601String();
    }

    public function endsAtNl(): string
    {
        return AmsterdamWallClock::toLocal($this->ends_at)->toIso8601String();
    }

    /**
     * The occurrence as every API returns it: {id, code, sequence, title, starts_at_utc, ends_at_utc, schedule_timezone,
     * starts_at_nl, ends_at_nl, status, revision}. Never carries a meeting link.
     *
     * @return array<string, mixed>
     */
    public function toApi(): array
    {
        return [
            'id'                => $this->id,
            'code'              => $this->code,
            'sequence'          => $this->sequence,
            'title'             => $this->title,
            'starts_at_utc'     => $this->starts_at?->clone()->utc()->toIso8601ZuluString(),
            'ends_at_utc'       => $this->ends_at?->clone()->utc()->toIso8601ZuluString(),
            'schedule_timezone' => $this->schedule_timezone,
            'starts_at_nl'      => $this->starts_at ? $this->startsAtNl() : null,
            'ends_at_nl'        => $this->ends_at ? $this->endsAtNl() : null,
            'status'            => $this->status,
            'revision'          => $this->revision,
        ];
    }
}
