<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Invoice extends Model
{
    protected $fillable = [
        'order_id',
        'user_id',
        'invoice_number',
        'pdf_path',
        'issued_at',
    ];

    protected $casts = [
        'issued_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /** @return array{name: ?string, email: ?string} who the customer on this invoice was: the order's snapshot (erased accounts), else the live account */
    public function buyerIdentity(): array
    {
        $fromOrder = $this->order?->buyerIdentity();

        return [
            'name'  => $fromOrder['name'] ?? $this->user?->name,
            'email' => $fromOrder['email'] ?? $this->user?->email,
        ];
    }

    public static function generateInvoiceNumber(): string
    {
        return 'INV-' . now()->format('Y') . '-' . str_pad((string) (static::whereYear('created_at', now()->year)->count() + 1), 5, '0', STR_PAD_LEFT);
    }
}
