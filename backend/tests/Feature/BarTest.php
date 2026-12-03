<?php

namespace Tests\Feature;

use App\Models\DrinkPrice;
use App\Models\Item;
use App\Models\ItemStoreSetting;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\Store;
use App\Models\User;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\TestCase;

/** The bar: spirits by the bottle and by the shot from one stock, and tabs. */
class BarTest extends TestCase
{
    use RefreshDatabase;

    private Store $bar;

    private User $owner;

    private User $cashier;

    private User $manager;

    private Item $bottle;

    private Item $shot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bar = Store::factory()->create(['name' => 'Ntinda', 'has_bar' => true]);
        $this->owner = User::factory()->create(['role' => User::ROLE_ADMIN, 'store_id' => null]);
        $this->cashier = User::factory()->create(['role' => User::ROLE_CASHIER, 'store_id' => $this->bar->id]);
        $this->manager = User::factory()->create(['role' => User::ROLE_STORE_MANAGER, 'store_id' => $this->bar->id]);

        $this->bottle = Item::create([
            'name' => 'Uganda Waragi 750ml', 'unit' => 'bottle', 'is_drink' => true, 'is_sellable' => true,
            'sell_category' => 'Drinks', 'tracks_stock' => true, 'is_active' => true,
        ]);
        ItemStoreSetting::backfillForItem($this->bottle);
        DrinkPrice::create(['item_id' => $this->bottle->id, 'price' => 45000, 'effective_from' => now()->toDateString(), 'is_active' => true]);

        // The owner adds the shot, sold from the bottle: 25 to a bottle.
        $id = $this->actingAs($this->owner)->postJson('/api/menu-items', [
            'name' => 'Uganda Waragi (shot)', 'category' => 'Drinks', 'price' => 3000,
            'portion_of_item_id' => $this->bottle->id, 'portions_per_unit' => 25,
        ])->assertCreated()->json('item.id');
        $this->shot = Item::findOrFail($id);

        StockMovement::create([
            'item_id' => $this->bottle->id, 'store_id' => $this->bar->id, 'type' => 'purchase', 'qty' => 2,
            'user_id' => $this->owner->id, 'occurred_at' => now(),
        ]);
    }

    private function bottles(): float
    {
        return round(app(StockService::class)->balance($this->bottle->id, $this->bar->id), 4);
    }

    private function menu(): Collection
    {
        return collect($this->actingAs($this->cashier)->getJson('/api/menu')->json())->keyBy('item.name');
    }

    private function line(Item $item, int $qty): array
    {
        return ['item_type' => 'item', 'item_id' => $item->id, 'qty' => $qty];
    }

    public function test_bottles_and_shots_sell_from_one_stock(): void
    {
        $menu = $this->menu();
        $this->assertEquals(2, $menu['Uganda Waragi 750ml']['balance']);
        $this->assertEquals(50, $menu['Uganda Waragi (shot)']['balance'], '2 bottles of 25 shots');
        $this->assertTrue($menu['Uganda Waragi (shot)']['tracks_stock']);

        $this->actingAs($this->cashier)->postJson('/api/sales', ['payment_method' => 'cash', 'lines' => [
            $this->line($this->bottle, 1), $this->line($this->shot, 5),
        ]])->assertCreated()->assertJsonPath('total', '60000.00');
        $this->assertSame(0.8, $this->bottles());
        $this->assertEquals(20, $this->menu()['Uganda Waragi (shot)']['balance']);

        $this->actingAs($this->cashier)->postJson('/api/sales', ['payment_method' => 'cash', 'lines' => [
            $this->line($this->shot, 21),
        ]])->assertUnprocessable()->assertJsonFragment([
            'Only 20 Uganda Waragi (shot) left at Ntinda (0.8 bottle of Uganda Waragi 750ml). Record the purchase first.',
        ]);
    }

    public function test_a_tab_takes_rounds_off_stock_and_is_a_sale_when_paid(): void
    {
        $tab = $this->actingAs($this->cashier)->postJson('/api/tabs', ['label' => 'Table 4'])->assertCreated()->json('id');
        $this->actingAs($this->cashier)->postJson('/api/tabs', ['label' => 'Table 4'])
            ->assertUnprocessable()->assertJsonValidationErrors('label');

        $this->actingAs($this->cashier)->postJson("/api/tabs/{$tab}/items", ['lines' => [$this->line($this->shot, 3)]])
            ->assertOk()->assertJsonPath('total', 9000);
        $row = $this->actingAs($this->cashier)->postJson("/api/tabs/{$tab}/items", ['lines' => [$this->line($this->bottle, 1)]])
            ->assertOk()->assertJsonPath('total', 54000)->json();
        $this->assertSame(0.88, $this->bottles(), 'served rounds left the shelf');
        $this->assertSame(0, Sale::count(), 'no takings until it is paid');

        // The bottle was sent back.
        $bottleLine = collect($row['items'])->firstWhere('name', 'Uganda Waragi 750ml')['id'];
        $this->actingAs($this->cashier)->postJson("/api/tabs/{$tab}/items/{$bottleLine}/void", ['reason' => 'Sent back'])
            ->assertOk()->assertJsonPath('total', 9000);
        $this->assertSame(1.88, $this->bottles());

        $open = $this->actingAs($this->cashier)->getJson('/api/tabs')->json('data');
        $this->assertCount(1, $open);

        $sale = $this->actingAs($this->cashier)->postJson("/api/tabs/{$tab}/close", ['payment_method' => 'momo'])
            ->assertCreated()->assertJsonPath('total', '9000.00')->assertJsonPath('payment_method', 'momo')->json();
        $this->assertCount(0, $this->actingAs($this->cashier)->getJson('/api/tabs')->json('data'));
        $this->actingAs($this->cashier)->postJson("/api/tabs/{$tab}/items", ['lines' => [$this->line($this->shot, 1)]])
            ->assertUnprocessable();

        // Voiding the sale puts its shots back, once.
        $this->actingAs($this->manager)->postJson("/api/sales/{$sale['id']}/void", ['reason' => 'Wrong tab'])->assertOk();
        $this->assertSame(2.0, $this->bottles());
    }

    public function test_only_the_manager_cancels_a_tab_with_drinks_on_it(): void
    {
        $tab = $this->actingAs($this->cashier)->postJson('/api/tabs', ['label' => 'John'])->json('id');
        $this->actingAs($this->cashier)->postJson("/api/tabs/{$tab}/items", ['lines' => [$this->line($this->shot, 5)]])->assertOk();

        $this->actingAs($this->cashier)->postJson("/api/tabs/{$tab}/cancel", ['reason' => 'Walked out'])->assertForbidden();
        $this->actingAs($this->manager)->postJson("/api/tabs/{$tab}/cancel", ['reason' => 'Walked out'])->assertOk();
        $this->assertSame(2.0, $this->bottles());
        $this->assertSame(0, Sale::count());
    }

    public function test_a_cashier_cannot_take_off_a_line_after_15_minutes(): void
    {
        $tab = $this->actingAs($this->cashier)->postJson('/api/tabs', ['label' => 'Bar stool 2'])->json('id');
        $line = $this->actingAs($this->cashier)->postJson("/api/tabs/{$tab}/items", ['lines' => [$this->line($this->shot, 1)]])->json('items.0.id');
        $this->travel(20)->minutes();
        $this->actingAs($this->cashier)->postJson("/api/tabs/{$tab}/items/{$line}/void", ['reason' => 'x'])->assertForbidden();
        $this->actingAs($this->manager)->postJson("/api/tabs/{$tab}/items/{$line}/void", ['reason' => 'x'])->assertOk();
    }
}
