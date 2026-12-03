<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\PlatePrice;
use App\Models\Store;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The hotel front desk: rooms, bookings, folios, check-in and check-out. */
class HotelTest extends TestCase
{
    use RefreshDatabase;

    private Store $hotel;

    private User $manager;

    private User $desk;

    private int $room;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-10 09:00', 'Africa/Kampala'));
        $this->travelTo(CarbonImmutable::parse('2026-12-10 09:00', 'Africa/Kampala'));
        PlatePrice::create(['store_id' => null, 'price' => 20000, 'effective_from' => '2026-01-01', 'is_active' => true]);
        $this->hotel = Store::factory()->create(['name' => 'Kabale Kigongi', 'has_rooms' => true]);
        $this->manager = User::factory()->create(['role' => User::ROLE_STORE_MANAGER, 'store_id' => $this->hotel->id]);
        $this->desk = User::factory()->create(['role' => User::ROLE_CASHIER, 'store_id' => $this->hotel->id]);
        $this->room = $this->actingAs($this->manager)->postJson('/api/rooms', ['number' => '101', 'type' => 'Double', 'rate' => 80000])
            ->assertCreated()->json('id');
    }

    private function book(array $extra = [])
    {
        return $this->actingAs($this->desk)->postJson('/api/bookings', [
            'room_id' => $this->room, 'guest_name' => 'Sarah N', 'guest_phone' => '0772000000',
            'check_in_date' => '2026-12-10', 'check_out_date' => '2026-12-12', ...$extra,
        ]);
    }

    public function test_only_the_manager_sets_up_rooms_and_only_where_there_are_rooms(): void
    {
        $this->actingAs($this->desk)->postJson('/api/rooms', ['number' => '102', 'rate' => 50000])->assertForbidden();
        $plain = Store::factory()->create();
        $boss = User::factory()->create(['role' => User::ROLE_STORE_MANAGER, 'store_id' => $plain->id]);
        $this->actingAs($boss)->postJson('/api/rooms', ['number' => '1', 'rate' => 50000])->assertUnprocessable();
        $this->actingAs($this->manager)->postJson('/api/rooms', ['number' => '101', 'rate' => 50000])
            ->assertUnprocessable()->assertJsonValidationErrors('number');
    }

    public function test_a_room_cannot_be_booked_twice_for_the_same_nights(): void
    {
        $this->book()->assertCreated()->assertJsonPath('status', 'reserved')->assertJsonPath('total', 160000);
        $this->book(['guest_name' => 'Other', 'check_in_date' => '2026-12-11', 'check_out_date' => '2026-12-13'])
            ->assertUnprocessable()->assertJsonFragment(['Room 101 is booked for Sarah N from 10 Dec to 12 Dec.']);
        // Leaving on the 12th frees the room that night.
        $this->book(['guest_name' => 'Next', 'check_in_date' => '2026-12-12', 'check_out_date' => '2026-12-13'])->assertCreated();
    }

    public function test_a_stay_from_booking_to_check_out(): void
    {
        $id = $this->book(['deposit' => 50000, 'deposit_method' => 'momo'])->assertCreated()
            ->assertJsonPath('paid', 50000)->assertJsonPath('balance', 110000)->json('id');

        $board = collect($this->actingAs($this->desk)->getJson('/api/hotel/board')->json('rooms'))->keyBy('number');
        $this->assertSame('arriving', $board['101']['status']);

        $this->actingAs($this->desk)->postJson("/api/bookings/{$id}/check-in")->assertOk()->assertJsonPath('status', 'checked_in');
        $board = collect($this->actingAs($this->desk)->getJson('/api/hotel/board')->json('rooms'))->keyBy('number');
        $this->assertSame('occupied', $board['101']['status']);
        $this->assertSame('Sarah N', $board['101']['booking']['guest_name']);

        // Lunch charged to the room, and laundry.
        $sale = $this->actingAs($this->desk)->postJson('/api/sales', [
            'payment_method' => 'room', 'booking_id' => $id, 'lines' => [['item_type' => 'plate', 'qty' => 2]],
        ])->assertCreated()->assertJsonPath('payment_method', 'room')->json('id');
        $this->actingAs($this->desk)->postJson("/api/bookings/{$id}/charges", ['description' => 'Laundry', 'amount' => 10000])
            ->assertCreated()->assertJsonPath('total', 210000)->assertJsonPath('balance', 160000);

        // A voided meal comes off the folio.
        $this->actingAs($this->manager)->postJson("/api/sales/{$sale}/void", ['reason' => 'Wrong room'])->assertOk();
        $this->assertSame(110000.0, Booking::find($id)->balance() - 10000);

        // Two nights later the guest leaves; check-out needs the bill settled.
        $this->travelTo(CarbonImmutable::parse('2026-12-12 10:00', 'Africa/Kampala'));
        $this->actingAs($this->desk)->postJson("/api/bookings/{$id}/check-out")
            ->assertUnprocessable()->assertJsonFragment(['UGX 120,000 is still owed by Sarah N. Take the payment to check out.']);
        $this->actingAs($this->desk)->postJson("/api/bookings/{$id}/check-out", ['amount' => 120000, 'method' => 'cash'])
            ->assertOk()->assertJsonPath('status', 'checked_out')->assertJsonPath('balance', 0)->assertJsonPath('room_charge', 160000);

        $summary = $this->actingAs($this->desk)->getJson('/api/hotel/summary')->json();
        $this->assertEquals(120000, $summary['collected']);
    }

    public function test_leaving_early_pays_for_the_nights_stayed(): void
    {
        $id = $this->book(['check_in_now' => true, 'check_out_date' => '2026-12-15'])->assertCreated()
            ->assertJsonPath('status', 'checked_in')->assertJsonPath('total', 400000)->json('id');
        $this->travelTo(CarbonImmutable::parse('2026-12-11 08:00', 'Africa/Kampala'));
        $this->actingAs($this->desk)->postJson("/api/bookings/{$id}/check-out", ['amount' => 80000, 'method' => 'card'])
            ->assertOk()->assertJsonPath('nights', 1)->assertJsonPath('room_charge', 80000);
    }

    public function test_a_meal_goes_only_on_a_guest_checked_in_here(): void
    {
        $id = $this->book()->json('id');
        $this->actingAs($this->desk)->postJson('/api/sales', [
            'payment_method' => 'room', 'booking_id' => $id, 'lines' => [['item_type' => 'plate', 'qty' => 1]],
        ])->assertUnprocessable()->assertJsonValidationErrors('booking_id');
    }

    public function test_a_reservation_is_cancelled_with_a_reason(): void
    {
        $id = $this->book()->json('id');
        $this->actingAs($this->desk)->postJson("/api/bookings/{$id}/cancel")->assertUnprocessable();
        $this->actingAs($this->desk)->postJson("/api/bookings/{$id}/cancel", ['reason' => 'Plans changed'])
            ->assertOk()->assertJsonPath('status', 'cancelled');
        $this->book(['guest_name' => 'Walk-in'])->assertCreated();
    }
}
