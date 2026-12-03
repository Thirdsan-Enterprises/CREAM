<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A guest's stay in a room, and its folio (what they owe and paid). */
#[Fillable([
    'store_id', 'room_id', 'guest_name', 'guest_phone', 'guest_id_number', 'guests',
    'check_in_date', 'check_out_date', 'rate', 'status', 'checked_in_at', 'checked_out_at',
    'notes', 'cancel_reason', 'created_by',
])]
class Booking extends Model
{
    public const RESERVED = 'reserved';

    public const CHECKED_IN = 'checked_in';

    public const CHECKED_OUT = 'checked_out';

    public const CANCELLED = 'cancelled';

    protected function casts(): array
    {
        return [
            'check_in_date' => 'immutable_date',
            'check_out_date' => 'immutable_date',
            'rate' => 'decimal:2',
            'guests' => 'integer',
            'checked_in_at' => 'datetime',
            'checked_out_at' => 'datetime',
        ];
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function charges(): HasMany
    {
        return $this->hasMany(BookingCharge::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(BookingPayment::class);
    }

    public function isActive(): bool
    {
        return in_array($this->status, [self::RESERVED, self::CHECKED_IN], true);
    }

    /**
     * Nights charged: the booked nights, or once checked out the nights
     * actually stayed (at least one).
     */
    public function nights(?CarbonImmutable $until = null): int
    {
        $end = $until ?? $this->check_out_date;

        return max(1, (int) $this->check_in_date->diffInDays($end));
    }

    public function roomCharge(): float
    {
        // Once checked out, the nights were frozen into a charge.
        if ($this->status === self::CHECKED_OUT) {
            return (float) $this->charges()->where('type', 'room')->whereNull('voided_at')->sum('amount');
        }

        return $this->nights() * (float) $this->rate;
    }

    public function otherCharges(): float
    {
        return (float) $this->charges()->where('type', '!=', 'room')->whereNull('voided_at')->sum('amount');
    }

    public function paid(): float
    {
        return (float) $this->payments()->sum('amount');
    }

    public function total(): float
    {
        return $this->roomCharge() + $this->otherCharges();
    }

    public function balance(): float
    {
        return round($this->total() - $this->paid(), 2);
    }

    /** Another live booking of this room overlaps these nights. */
    public static function clashes(int $roomId, string $from, string $to, ?int $except = null): ?self
    {
        return self::query()
            ->where('room_id', $roomId)
            ->whereIn('status', [self::RESERVED, self::CHECKED_IN])
            ->when($except, fn ($q) => $q->where('id', '!=', $except))
            ->whereDate('check_in_date', '<', $to)
            ->whereDate('check_out_date', '>', $from)
            ->first();
    }
}
