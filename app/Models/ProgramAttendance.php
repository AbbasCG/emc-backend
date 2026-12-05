<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Confirmed attendance of one participant at one meeting. `present` and `late` count as «الحضور المؤكد». */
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
