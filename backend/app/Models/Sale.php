<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['store_id', 'sold_by', 'payment_method', 'customer_id', 'customer_lpo_id', 'booking_id', 'total', 'discount', 'discount_note', 'sold_at', 'voided_at', 'voided_by', 'void_reason'])]
class Sale extends Model
{
    public const PAYMENT_CASH = 'cash';

    public const PAYMENT_MOMO = 'momo';

    public const PAYMENT_AIRTEL = 'airtel';

    public const PAYMENT_ACCOUNT = 'account';

    public const PAYMENT_LPO = 'lpo';

    /** Put on a hotel guest's room, paid at check-out. */
    public const PAYMENT_ROOM = 'room';

    protected function casts(): array
    {
        return [
            'total' => 'decimal:2',
            'discount' => 'decimal:2',
            'sold_at' => 'datetime',
            'voided_at' => 'datetime',
        ];
    }

    /** Sales that count: everything except voided ones. */
    public function scopeCounted(Builder $query): void
    {
        $query->whereNull('voided_at');
    }

    public function isVoided(): bool
    {
        return $this->voided_at !== null;
    }

    public function voidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function soldBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sold_by');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(SaleItem::class);
    }
}
