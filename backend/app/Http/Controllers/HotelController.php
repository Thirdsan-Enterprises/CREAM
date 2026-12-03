<?php

namespace App\Http\Controllers;

use App\Models\Booking;
use App\Models\BookingCharge;
use App\Models\BookingPayment;
use App\Models\EditLog;
use App\Models\Room;
use App\Models\Store;
use App\Models\User;
use App\Services\StockService;
use App\Support\StoreScope;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The hotel front desk: rooms, bookings, check-in and check-out, and each
 * guest's folio. Only at branches with rooms (Settings > Branches).
 */
class HotelController extends Controller
{
    private function hotel(User $user, ?int $requested): Store
    {
        $storeId = StoreScope::resolveRequired($user, $requested);
        StoreScope::assertAccess($user, $storeId);
        $store = Store::findOrFail($storeId);
        if (! $store->has_rooms) {
            throw ValidationException::withMessages(['store_id' => ["{$store->name} has no hotel rooms. Turn them on in Settings > Branches."]]);
        }

        return $store;
    }

    private function assertManages(User $user): void
    {
        if (! $user->isAdmin() && $user->role !== User::ROLE_STORE_MANAGER) {
            abort(403, 'Only the owner or the manager sets up rooms and rates.');
        }
    }

    private static function today(): string
    {
        return CarbonImmutable::now(config('app.business_timezone'))->toDateString();
    }

    // ----- Rooms -----------------------------------------------------------

    /**
     * Every room with what is happening in it today: occupied (and by whom),
     * arriving today, or free; for the front desk's room board.
     */
    public function board(Request $request)
    {
        $store = $this->hotel($request->user(), $request->integer('store_id') ?: null);
        $today = self::today();
        $rooms = Room::where('store_id', $store->id)->where('is_active', true)->orderBy('number')->get();
        $live = Booking::whereIn('room_id', $rooms->pluck('id'))
            ->whereIn('status', [Booking::RESERVED, Booking::CHECKED_IN])
            ->orderBy('check_in_date')->get()->groupBy('room_id');

        return response()->json([
            'store_id' => $store->id,
            'today' => $today,
            'rooms' => $rooms->map(function (Room $room) use ($live, $today) {
                $bookings = $live[$room->id] ?? collect();
                $inHouse = $bookings->firstWhere('status', Booking::CHECKED_IN);
                $arriving = $bookings->first(fn ($b) => $b->status === Booking::RESERVED && $b->check_in_date->toDateString() <= $today);
                $next = $bookings->first(fn ($b) => $b->status === Booking::RESERVED && $b->check_in_date->toDateString() > $today);
                $current = $inHouse ?? $arriving;

                return [
                    ...$room->only(['id', 'number', 'type', 'notes']),
                    'rate' => (float) $room->rate,
                    'status' => $inHouse ? 'occupied' : ($arriving ? 'arriving' : 'free'),
                    'booking' => $current ? $this->bookingRow($current) : null,
                    'next_booking' => $next ? $this->bookingRow($next) : null,
                ];
            })->values(),
        ]);
    }

    public function storeRoom(Request $request)
    {
        $user = $request->user();
        $this->assertManages($user);
        $store = $this->hotel($user, $request->integer('store_id') ?: null);
        $data = $request->validate([
            'number' => ['required', 'string', 'max:20', Rule::unique('rooms')->where('store_id', $store->id)],
            'type' => ['nullable', 'string', 'max:50'],
            'rate' => ['required', 'numeric', 'gt:0'],
            'notes' => ['nullable', 'string', 'max:255'],
        ], ['number.unique' => 'There is already a room with this number.']);

        $room = Room::create([...$data, 'store_id' => $store->id, 'type' => $data['type'] ?? 'Standard']);

        return response()->json($room, 201);
    }

    public function updateRoom(Request $request, Room $room)
    {
        $user = $request->user();
        $this->assertManages($user);
        StoreScope::assertAccess($user, $room->store_id);
        $data = $request->validate([
            'number' => ['sometimes', 'string', 'max:20', Rule::unique('rooms')->where('store_id', $room->store_id)->ignore($room->id)],
            'type' => ['sometimes', 'string', 'max:50'],
            'rate' => ['sometimes', 'numeric', 'gt:0'],
            'is_active' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:255'],
            'reason' => ['required_with:rate', 'nullable', 'string', 'max:500'],
        ], ['reason.required_with' => 'Say why the rate is changing.']);

        $before = ['rate' => (float) $room->rate];
        $room->update(collect($data)->except('reason')->all());
        if (isset($data['rate']) && (float) $data['rate'] !== $before['rate']) {
            EditLog::record($user, 'room', $room->id, "Room {$room->number}", 'price_changed',
                ['rate' => ['from' => $before['rate'], 'to' => (float) $room->rate]], $data['reason'], $room->store_id);
        }

        return response()->json($room->fresh());
    }

    // ----- Bookings --------------------------------------------------------

    /** Bookings at the branch: ?status=, ?from=&to= (stay dates). */
    public function bookings(Request $request)
    {
        $store = $this->hotel($request->user(), $request->integer('store_id') ?: null);
        $query = Booking::where('store_id', $store->id)->with('room:id,number,type')->orderByDesc('check_in_date');
        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }
        if ($request->filled('from')) {
            $query->whereDate('check_out_date', '>=', $request->date('from')->toDateString());
        }
        if ($request->filled('to')) {
            $query->whereDate('check_in_date', '<=', $request->date('to')->toDateString());
        }

        return response()->json(['data' => $query->limit(200)->get()->map(fn (Booking $b) => $this->bookingRow($b))->values()]);
    }

    /** A reservation, or with check_in_now a walk-in checked in at once. */
    public function storeBooking(Request $request)
    {
        $user = $request->user();
        $data = $request->validate([
            'room_id' => ['required', 'exists:rooms,id'],
            'guest_name' => ['required', 'string', 'max:150'],
            'guest_phone' => ['nullable', 'string', 'max:30'],
            'guest_id_number' => ['nullable', 'string', 'max:50'],
            'guests' => ['nullable', 'integer', 'min:1', 'max:20'],
            'check_in_date' => ['required', 'date'],
            'check_out_date' => ['required', 'date', 'after:check_in_date'],
            'rate' => ['nullable', 'numeric', 'gt:0'],
            'notes' => ['nullable', 'string', 'max:500'],
            'deposit' => ['nullable', 'numeric', 'gt:0'],
            'deposit_method' => ['required_with:deposit', Rule::in(BookingPayment::METHODS)],
            'check_in_now' => ['sometimes', 'boolean'],
        ], [
            'check_out_date.after' => 'Check-out must be after check-in.',
            'guest_name.required' => "Enter the guest's name.",
        ]);
        $room = Room::findOrFail($data['room_id']);
        $store = $this->hotel($user, $room->store_id);
        if (! $room->is_active) {
            throw ValidationException::withMessages(['room_id' => ["Room {$room->number} is out of use."]]);
        }
        $from = CarbonImmutable::parse($data['check_in_date'])->toDateString();
        $to = CarbonImmutable::parse($data['check_out_date'])->toDateString();
        $checkInNow = (bool) ($data['check_in_now'] ?? false);
        if ($checkInNow && $from !== self::today()) {
            throw ValidationException::withMessages(['check_in_date' => ['A walk-in checks in today.']]);
        }
        if (! $checkInNow && $from < self::today()) {
            throw ValidationException::withMessages(['check_in_date' => ['Check-in cannot be in the past.']]);
        }

        $booking = DB::transaction(function () use ($data, $room, $store, $from, $to, $user, $checkInNow) {
            Room::whereKey($room->id)->lockForUpdate()->first();
            if ($clash = Booking::clashes($room->id, $from, $to)) {
                throw ValidationException::withMessages(['room_id' => [
                    "Room {$room->number} is booked for {$clash->guest_name} from "
                    .$clash->check_in_date->format('j M').' to '.$clash->check_out_date->format('j M').'.',
                ]]);
            }
            if ($checkInNow && Booking::where('room_id', $room->id)->where('status', Booking::CHECKED_IN)->exists()) {
                throw ValidationException::withMessages(['room_id' => ["Room {$room->number} is occupied."]]);
            }
            $booking = Booking::create([
                'store_id' => $store->id,
                'room_id' => $room->id,
                'guest_name' => trim($data['guest_name']),
                'guest_phone' => $data['guest_phone'] ?? null,
                'guest_id_number' => $data['guest_id_number'] ?? null,
                'guests' => $data['guests'] ?? 1,
                'check_in_date' => $from,
                'check_out_date' => $to,
                'rate' => $data['rate'] ?? $room->rate,
                'status' => $checkInNow ? Booking::CHECKED_IN : Booking::RESERVED,
                'checked_in_at' => $checkInNow ? now() : null,
                'notes' => $data['notes'] ?? null,
                'created_by' => $user->id,
            ]);
            if (! empty($data['deposit'])) {
                $booking->payments()->create([
                    'amount' => $data['deposit'], 'method' => $data['deposit_method'],
                    'note' => 'Deposit', 'recorded_by' => $user->id, 'paid_at' => now(),
                ]);
            }

            return $booking;
        });

        return response()->json($this->folio($booking->fresh()), 201);
    }

    public function showBooking(Request $request, Booking $booking)
    {
        StoreScope::assertAccess($request->user(), $booking->store_id);

        return response()->json($this->folio($booking));
    }

    public function checkIn(Request $request, Booking $booking)
    {
        StoreScope::assertAccess($request->user(), $booking->store_id);
        if ($booking->status !== Booking::RESERVED) {
            throw ValidationException::withMessages(['booking' => ["{$booking->guest_name} is not waiting to check in."]]);
        }
        if ($booking->check_in_date->toDateString() > self::today()) {
            throw ValidationException::withMessages(['booking' => ["{$booking->guest_name} is booked from ".$booking->check_in_date->format('j M').'. Change the dates first.']]);
        }
        if (Booking::where('room_id', $booking->room_id)->where('status', Booking::CHECKED_IN)->exists()) {
            throw ValidationException::withMessages(['booking' => ["Room {$booking->room->number} is still occupied. Check the guest out first."]]);
        }
        $booking->update(['status' => Booking::CHECKED_IN, 'checked_in_at' => now()]);

        return response()->json($this->folio($booking->fresh()));
    }

    /** A payment or deposit towards the folio. */
    public function addPayment(Request $request, Booking $booking)
    {
        $user = $request->user();
        StoreScope::assertAccess($user, $booking->store_id);
        $this->assertOpenFolio($booking);
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0'],
            'method' => ['required', Rule::in(BookingPayment::METHODS)],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        $booking->payments()->create([...$data, 'recorded_by' => $user->id, 'paid_at' => now()]);

        return response()->json($this->folio($booking->fresh()), 201);
    }

    /** Laundry, minibar, a damaged item: something to pay at check-out. */
    public function addCharge(Request $request, Booking $booking)
    {
        $user = $request->user();
        StoreScope::assertAccess($user, $booking->store_id);
        if ($booking->status !== Booking::CHECKED_IN) {
            throw ValidationException::withMessages(['booking' => ['Charges go on a guest who is checked in.']]);
        }
        $data = $request->validate([
            'description' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'gt:0'],
        ]);
        $booking->charges()->create([...$data, 'type' => 'other', 'recorded_by' => $user->id]);

        return response()->json($this->folio($booking->fresh()), 201);
    }

    /**
     * The guest leaves: the nights stayed are charged, a final payment can be
     * taken in the same step, and the folio must then be settled.
     */
    public function checkOut(Request $request, Booking $booking)
    {
        $user = $request->user();
        StoreScope::assertAccess($user, $booking->store_id);
        if ($booking->status !== Booking::CHECKED_IN) {
            throw ValidationException::withMessages(['booking' => ["{$booking->guest_name} is not checked in."]]);
        }
        $data = $request->validate([
            'amount' => ['nullable', 'numeric', 'gt:0'],
            'method' => ['required_with:amount', Rule::in(BookingPayment::METHODS)],
        ]);

        DB::transaction(function () use ($booking, $data, $user) {
            $today = CarbonImmutable::parse(self::today());
            // Leaving early or late: charge the nights actually stayed.
            $nights = $booking->nights(max($today, $booking->check_in_date->addDay()));
            $roomCharge = $nights * (float) $booking->rate;
            if (! empty($data['amount'])) {
                $booking->payments()->create([
                    'amount' => $data['amount'], 'method' => $data['method'],
                    'note' => 'At check-out', 'recorded_by' => $user->id, 'paid_at' => now(),
                ]);
            }
            $due = round($roomCharge + $booking->otherCharges() - $booking->paid(), 2);
            if ($due > 0) {
                throw ValidationException::withMessages(['amount' => [
                    'UGX '.number_format($due)." is still owed by {$booking->guest_name}. Take the payment to check out.",
                ]]);
            }
            $booking->charges()->create([
                'type' => 'room',
                'description' => $nights.' '.($nights === 1 ? 'night' : 'nights').' at UGX '.number_format((float) $booking->rate),
                'amount' => $roomCharge,
                'recorded_by' => $user->id,
            ]);
            $booking->update([
                'status' => Booking::CHECKED_OUT,
                'checked_out_at' => now(),
                'check_out_date' => max($today, $booking->check_in_date->addDay())->toDateString(),
            ]);
        });

        return response()->json($this->folio($booking->fresh()));
    }

    public function cancel(Request $request, Booking $booking)
    {
        $user = $request->user();
        StoreScope::assertAccess($user, $booking->store_id);
        if ($booking->status !== Booking::RESERVED) {
            throw ValidationException::withMessages(['booking' => ['Only a reservation not yet checked in can be cancelled.']]);
        }
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']], [
            'reason.required' => 'Say why the booking is cancelled.',
        ]);
        $booking->update(['status' => Booking::CANCELLED, 'cancel_reason' => trim($data['reason'])]);
        EditLog::record($user, 'booking', $booking->id, "Booking: {$booking->guest_name}, room {$booking->room->number}",
            'cancelled', ['status' => ['from' => 'reserved', 'to' => 'cancelled']], $data['reason'], $booking->store_id);

        return response()->json($this->folio($booking->fresh()));
    }

    /** Takings of the front desk today (or ?date=): payments by method, nights sold. */
    public function summary(Request $request)
    {
        $store = $this->hotel($request->user(), $request->integer('store_id') ?: null);
        $day = $request->filled('date') ? CarbonImmutable::parse($request->input('date'), config('app.business_timezone')) : CarbonImmutable::now(config('app.business_timezone'));
        $from = $day->startOfDay()->utc();
        $to = $day->endOfDay()->utc();
        $payments = BookingPayment::whereHas('booking', fn ($q) => $q->where('store_id', $store->id))
            ->whereBetween('paid_at', [$from, $to])->get();
        $rooms = Room::where('store_id', $store->id)->where('is_active', true)->count();
        $occupied = Booking::where('store_id', $store->id)->where('status', Booking::CHECKED_IN)->count();

        return response()->json([
            'date' => $day->toDateString(),
            'collected' => (float) $payments->sum('amount'),
            'by_method' => $payments->groupBy('method')->map(fn ($p, $m) => ['method' => $m, 'total' => (float) $p->sum('amount')])->values(),
            'rooms' => $rooms,
            'occupied' => $occupied,
            'occupancy_pct' => $rooms ? round($occupied / $rooms * 100) : 0,
            'arrivals' => Booking::where('store_id', $store->id)->where('status', Booking::RESERVED)->whereDate('check_in_date', $day->toDateString())->count(),
            'departures' => Booking::where('store_id', $store->id)->where('status', Booking::CHECKED_IN)->whereDate('check_out_date', '<=', $day->toDateString())->count(),
        ]);
    }

    private function assertOpenFolio(Booking $booking): void
    {
        if (! $booking->isActive()) {
            throw ValidationException::withMessages(['booking' => ["{$booking->guest_name}'s stay is closed."]]);
        }
    }

    private function bookingRow(Booking $b): array
    {
        return [
            'id' => $b->id,
            'room_id' => $b->room_id,
            'room' => $b->room?->number,
            'guest_name' => $b->guest_name,
            'guest_phone' => $b->guest_phone,
            'guests' => $b->guests,
            'check_in_date' => $b->check_in_date->toDateString(),
            'check_out_date' => $b->check_out_date->toDateString(),
            'nights' => $b->nights(),
            'rate' => (float) $b->rate,
            'status' => $b->status,
            'balance' => $b->balance(),
        ];
    }

    private function folio(Booking $b): array
    {
        $b->load(['room', 'charges', 'payments.recordedBy:id,name']);

        return [
            ...$this->bookingRow($b),
            'guest_id_number' => $b->guest_id_number,
            'notes' => $b->notes,
            'checked_in_at' => $b->checked_in_at,
            'checked_out_at' => $b->checked_out_at,
            'room_charge' => $b->roomCharge(),
            'charges' => $b->charges->whereNull('voided_at')->where('type', '!=', 'room')->values()->map(fn (BookingCharge $c) => [
                'id' => $c->id, 'type' => $c->type, 'description' => $c->description,
                'amount' => (float) $c->amount, 'sale_id' => $c->sale_id, 'at' => $c->created_at,
            ]),
            'payments' => $b->payments->map(fn (BookingPayment $p) => [
                'id' => $p->id, 'amount' => (float) $p->amount, 'method' => $p->method,
                'note' => $p->note, 'by' => $p->recordedBy?->name, 'at' => $p->paid_at,
            ]),
            'total' => $b->total(),
            'paid' => $b->paid(),
        ];
    }
}
