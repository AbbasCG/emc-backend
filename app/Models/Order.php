<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Order extends Model
{
    protected $fillable = [
        'user_id',
        'course_id',
        'learning_path_id',
        'order_number',
        'type',
        'subtotal',
        'discount_amount',
        'coupon_id',
        'coupon_code_snapshot',
        'discount_type_snapshot',
        'discount_value_snapshot',
        'tax_amount',
        'total',
        'currency',
        'status',
        'payment_provider',
        'provider_session_id',
        'provider_payment_intent_id',
        'paid_at',
        'metadata',
        'buyer_snapshot',
    ];

    protected $casts = [
        'metadata' => 'array',
        'buyer_snapshot' => 'array',
        'paid_at'  => 'datetime',
        'subtotal' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'discount_value_snapshot' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'total'    => 'decimal:2',
    ];

    /** withTrashed: an erased (anonymized) buyer must still resolve, so finance screens keep the user id and the «حساب محذوف» label. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /** @return array{name: ?string, email: ?string} the buyer as the retained record says (the snapshot taken at erasure wins over the live account) */
    public function buyerIdentity(): array
    {
        $snapshot = is_array($this->buyer_snapshot) ? $this->buyer_snapshot : [];

        return [
            'name'  => $snapshot['name'] ?? $this->user?->name,
            'email' => $snapshot['email'] ?? $this->user?->email,
        ];
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function learningPath(): BelongsTo
    {
        return $this->belongsTo(LearningPath::class);
    }

    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /** Open items waiting for a financial decision on this order (money received, enrollment withheld). */
    public function reconciliations(): HasMany
    {
        return $this->hasMany(PaymentReconciliation::class);
    }

    public function invoice(): HasOne
    {
        return $this->hasOne(Invoice::class);
    }

    public static function generateOrderNumber(): string
    {
        return 'ORD-' . strtoupper(substr(uniqid('', true), -8)) . '-' . now()->format('ymd');
    }
}
