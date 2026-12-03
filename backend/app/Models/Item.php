<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['name', 'unit', 'category', 'is_drink', 'is_sellable', 'sell_category', 'tracks_stock', 'daily_stock', 'portion_of_item_id', 'portions_per_unit', 'is_active'])]
class Item extends Model
{
    use HasFactory;

    protected function casts(): array
    {
        return [
            'is_drink' => 'boolean',
            'is_sellable' => 'boolean',
            'tracks_stock' => 'boolean',
            'daily_stock' => 'boolean',
            'portions_per_unit' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function storeSettings(): HasMany
    {
        return $this->hasMany(ItemStoreSetting::class);
    }

    public function stockMovements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }
}
