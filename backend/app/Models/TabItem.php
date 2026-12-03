<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One line of a round on a tab, taken off stock when it was served. */
#[Fillable(['tab_id', 'item_type', 'item_id', 'qty', 'unit_price', 'line_total', 'added_by', 'voided_at', 'voided_by', 'void_reason'])]
class TabItem extends Model
{
    protected function casts(): array
    {
        return [
            'qty' => 'decimal:2',
            'unit_price' => 'decimal:2',
            'line_total' => 'decimal:2',
            'voided_at' => 'datetime',
        ];
    }

    public function tab(): BelongsTo
    {
        return $this->belongsTo(Tab::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    public function addedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'added_by');
    }

    /** The stock movements of this line are labelled with this note. */
    public function stockNote(): string
    {
        return "Tab item #{$this->id}";
    }
}
