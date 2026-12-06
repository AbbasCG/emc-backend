<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Confirmed attendance of one participant at one meeting. `present` and `late` count as «الحضور المؤكد».
 * A workshop's rows are written by the join itself (source `emc`); a course's by its sheet (source `sheet` / `direct`).
 */
class ProgramAttendance extends Model
{
    public const PRESENT = 'present';
    public const ABSENT  = 'absent';
    public const LATE    = 'late';
    public const EXCUSED = 'excused';

    public const STATUSES = [self::PRESENT, self::ABSENT, self::LATE, self::EXCUSED];

    /** Statuses that count as attended. */
    public const ATTENDED = [self::PRESENT, self::LATE];

    public const SOURCE_SHEET  = 'sheet';
    public const SOURCE_DIRECT = 'direct';
    /** A workshop participant whose «انضم الآن» the server accepted: recorded present automatically and finally (confirmed_by null). */
    public const SOURCE_EMC    = 'emc';

    /** The only statuses the instructor / programs team set on a course sheet through the program-journey attendance API. */
    public const SHEET_STATUSES = [self::PRESENT, self::ABSENT];

    protected $table = 'program_attendances';

    protected $fillable = ['occurrence_id', 'user_id', 'status', 'source', 'confirmed_by', 'confirmed_at', 'notes'];

    protected function casts(): array
    {
        return ['confirmed_at' => 'datetime'];
    }

    public function occurrence(): BelongsTo
    {
        return $this->belongsTo(ProgramOccurrence::class, 'occurrence_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }
}
