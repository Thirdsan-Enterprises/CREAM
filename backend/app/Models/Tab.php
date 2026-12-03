<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A bar tab: rounds for a table or a customer, paid when it is closed. */
#[Fillable(['store_id', 'label', 'opened_by', 'opened_at', 'closed_at', 'sale_id', 'cancelled_at', 'cancel_reason'])]
class Tab extends Model
{
    protected function casts(): array
    {
        return [
            'opened_at' => 'datetime',
            'closed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function openedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(TabItem::class);
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function isOpen(): bool
    {
        return $this->closed_at === null && $this->cancelled_at === null;
    }

    /** What is owed now: the rounds not taken off. */
    public function total(): float
    {
        return (float) $this->items()->whereNull('voided_at')->sum('line_total');
    }
}
