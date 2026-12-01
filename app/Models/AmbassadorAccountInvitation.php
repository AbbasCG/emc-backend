<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One invitation link for an ambassador whose account the platform created. Never holds the token itself, only its hash.
 *
 * @property int $id
 * @property int $ambassador_application_id
 * @property int $user_id
 * @property string $token_hash
 */
class AmbassadorAccountInvitation extends Model
{
    protected $guarded = [];

    protected $casts = [
        'expires_at' => 'datetime',
        'used_at'    => 'datetime',
        'revoked_at' => 'datetime',
    ];

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(AmbassadorApplication::class, 'ambassador_application_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Neither completed nor replaced by a newer link (it may still be expired). */
    public function isOpen(): bool
    {
        return $this->used_at === null && $this->revoked_at === null;
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }
}
