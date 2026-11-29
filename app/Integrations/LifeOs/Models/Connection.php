<?php

namespace App\Integrations\LifeOs\Models;

use App\Integrations\LifeOs\Enums\CircuitState;
use App\Integrations\LifeOs\Enums\ConnectionStatus;
use App\Integrations\LifeOs\Enums\TitleMode;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Connection identity: EMC user + account_key + owner_ref. `generation` is bumped on every
 * identity or secret change; work stamped with an older generation must never be sent.
 * The secret is encrypted at rest and never serialized.
 */
class Connection extends Model
{
    protected $table = 'lifeos_connections';

    protected $fillable = [
        'user_id', 'account_key', 'lifeos_host', 'public_id', 'secret_encrypted', 'owner_ref',
        'status', 'generation', 'title_mode', 'schema_version',
        'circuit_state', 'consecutive_failures', 'circuit_opened_at', 'circuit_retry_at',
        'last_failure_at', 'last_error_code',
        'verified_at', 'last_ping_at', 'initial_sync_completed_at', 'disconnected_at', 'disconnect_reason',
    ];

    protected $hidden = ['secret_encrypted'];

    protected $attributes = [
        'account_key' => 'default',
        'status' => 'pending',
        'generation' => 1,
        'title_mode' => 'real',
        'schema_version' => 2,
        'circuit_state' => 'closed',
        'consecutive_failures' => 0,
    ];

    protected function casts(): array
    {
        return [
            'secret_encrypted' => 'encrypted',
            'status' => ConnectionStatus::class,
            'title_mode' => TitleMode::class,
            'circuit_state' => CircuitState::class,
            'generation' => 'integer',
            'schema_version' => 'integer',
            'consecutive_failures' => 'integer',
            'circuit_opened_at' => 'datetime',
            'circuit_retry_at' => 'datetime',
            'last_failure_at' => 'datetime',
            'verified_at' => 'datetime',
            'last_ping_at' => 'datetime',
            'initial_sync_completed_at' => 'datetime',
            'disconnected_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function streams(): HasMany
    {
        return $this->hasMany(DeliveryStream::class, 'connection_id');
    }

    public function outboxEvents(): HasMany
    {
        return $this->hasMany(OutboxEvent::class, 'connection_id');
    }
}
