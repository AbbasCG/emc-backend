<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The attendance sheet of one meeting: draft, then approved (after which only managers may edit it). */
class ProgramAttendanceSheet extends Model
{
    public const DRAFT    = 'draft';
    public const APPROVED = 'approved';

    protected $table = 'program_attendance_sheets';

    protected $fillable = ['occurrence_id', 'approved_by', 'approved_at', 'status'];

    protected function casts(): array
    {
        return ['approved_at' => 'datetime'];
    }

    public function occurrence(): BelongsTo
    {
        return $this->belongsTo(ProgramOccurrence::class, 'occurrence_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function isApproved(): bool
    {
        return $this->status === self::APPROVED;
    }
}
