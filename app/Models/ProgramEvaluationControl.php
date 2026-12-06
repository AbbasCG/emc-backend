<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The per-program control of the post-program evaluation (one row per program, created lazily; no row = the defaults). Every rule
 * about it lives in App\Services\ProgramEvaluationControlService; this model only holds the columns.
 */
class ProgramEvaluationControl extends Model
{
    public const SCHEDULED = 'scheduled';
    public const OPEN      = 'open';
    public const PAUSED    = 'paused';
    public const CANCELLED = 'cancelled';

    public const MODE_7D     = '7d';
    public const MODE_30D    = '30d';
    public const MODE_CUSTOM = 'custom';
    public const MODE_NONE   = 'none';

    public const MODES = [self::MODE_7D, self::MODE_30D, self::MODE_CUSTOM, self::MODE_NONE];

    protected $table = 'program_evaluation_controls';

    protected $fillable = [
        'course_id', 'status', 'validity_mode', 'custom_expires_at', 'first_opened_at', 'expires_at', 'paused_at', 'cancelled_at', 'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'custom_expires_at' => 'datetime',
            'first_opened_at'   => 'datetime',
            'expires_at'        => 'datetime',
            'paused_at'         => 'datetime',
            'cancelled_at'      => 'datetime',
        ];
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }
}
