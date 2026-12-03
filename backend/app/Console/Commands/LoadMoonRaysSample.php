<?php

namespace App\Console\Commands;

use App\Models\DrinkPrice;
use App\Models\Item;
use App\Models\ItemStoreSetting;
use App\Models\Room;
use App\Models\Store;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * A general starting menu for Moon Rays with SAMPLE prices, until the
 * client confirms theirs: restaurant, drinks and beers everywhere; spirits
 * by the bottle and the shot at the bar (Ntinda); room service and rooms at
 * the lodge (Kigongi); and a kitchen stock list. The owner changes any of it
 * in Settings > Prices & menu, Stocking > Items and Hotel > Rooms & rates.
 * Safe to run again: nothing already there is changed.
 *
 *   php artisan moonrays:load-sample
 */
class LoadMoonRaysSample extends Command
{
    protected $signature = 'moonrays:load-sample';

    protected $description = 'Load the Moon Rays sample menu, bar, room service, rooms and kitchen stock';

    /** [heading, name, unit, price, counted on a shelf, branch codes or null for all] */
    public const MENU = [
        ['Breakfast', 'Milk Tea', 'cup', 3000, false, null],
        ['Breakfast', 'African Spiced Tea', 'cup', 3500, false, null],
        ['Breakfast', 'Black Coffee', 'cup', 4000, false, null],
        ['Breakfast', 'Cafe Latte', 'cup', 6000, false, null],
        ['Breakfast', 'Rolex', 'piece', 5000, false, null],
        ['Breakfast', 'Spanish Omelette', 'plate', 7000, false, null],
        ['Breakfast', 'Full Breakfast', 'plate', 18000, false, null],
        ['Breakfast', 'Pancakes', 'plate', 6000, false, null],
        ['Breakfast', 'Chapati', 'piece', 1500, false, null],
        ['Breakfast', 'Mandazi', 'piece', 1000, false, null],
        ['Breakfast', 'Fresh Fruit Plate', 'plate', 6000, false, null],
        ['Breakfast', 'Katogo', 'plate', 8000, false, null],

        ['Lunch', 'Local Buffet', 'plate', 20000, false, null],
        ['Lunch', 'Beef Stew & Matooke', 'plate', 18000, false, null],
        ['Lunch', 'Chicken Stew', 'plate', 22000, false, null],
        ['Lunch', 'Whole Tilapia', 'plate', 30000, false, null],
        ['Lunch', 'Goat Stew', 'plate', 20000, false, null],
        ['Lunch', 'Beans & Rice', 'plate', 12000, false, null],
        ['Lunch', 'Pilau', 'plate', 15000, false, null],
        ['Lunch', 'Chicken & Chips', 'plate', 20000, false, null],
        ['Lunch', 'Vegetable Curry', 'plate', 14000, false, null],

        ['Snacks', 'Samosas (3)', 'plate', 4500, false, null],
        ['Snacks', 'Chips', 'plate', 7000, false, null],
        ['Snacks', 'Beef Burger', 'piece', 18000, false, null],
        ['Snacks', 'Club Sandwich', 'plate', 16000, false, null],
        ['Snacks', 'Margherita Pizza', 'piece', 30000, false, null],
        ['Snacks', 'Chicken Wings', 'plate', 20000, false, null],

        ['Drinks', 'Soda 300ml', 'bottle', 2000, true, null],
        ['Drinks', 'Water 500ml', 'bottle', 1500, true, null],
        ['Drinks', 'Water 1.5L', 'bottle', 3000, true, null],
        ['Drinks', 'Fresh Passion Juice', 'glass', 5000, false, null],
        ['Drinks', 'Mango Juice', 'glass', 6000, false, null],
        ['Drinks', 'Minute Maid', 'bottle', 3500, true, null],
        ['Drinks', 'Red Bull', 'can', 6000, true, null],

        ['Bar', 'Nile Special', 'bottle', 5000, true, null],
        ['Bar', 'Club Pilsener', 'bottle', 5000, true, null],
        ['Bar', 'Bell Lager', 'bottle', 5000, true, null],
        ['Bar', 'Guinness', 'bottle', 6000, true, null],
        ['Bar', 'Tusker Lite', 'bottle', 5000, true, null],
        ['Bar', 'Uganda Waragi 750ml', 'bottle', 45000, true, ['NTINDA']],
        ['Bar', 'Johnnie Walker Red 750ml', 'bottle', 120000, true, ['NTINDA']],
        ['Bar', 'Smirnoff Vodka 750ml', 'bottle', 70000, true, ['NTINDA']],
        ['Bar', "Gilbey's Gin 750ml", 'bottle', 60000, true, ['NTINDA']],
        ['Bar', 'Red Wine 750ml', 'bottle', 60000, true, ['NTINDA']],

        ['Room service', 'Room Service Breakfast', 'tray', 25000, false, ['KIGONGI']],
        ['Room service', 'Room Service Dinner', 'tray', 35000, false, ['KIGONGI']],
        ['Room service', 'Tea or Coffee in Room', 'pot', 6000, false, ['KIGONGI']],
        ['Room service', 'Laundry (per bag)', 'bag', 15000, false, ['KIGONGI']],

        ['Packing', 'Takeaway Box', 'piece', 1000, false, null],
    ];

    /** [bottle, the portion's name, portions per bottle, portion price] */
    public const PORTIONS = [
        ['Uganda Waragi 750ml', 'Uganda Waragi (shot)', 25, 3000],
        ['Johnnie Walker Red 750ml', 'Johnnie Walker Red (shot)', 25, 6000],
        ['Smirnoff Vodka 750ml', 'Smirnoff Vodka (shot)', 25, 4000],
        ["Gilbey's Gin 750ml", "Gilbey's Gin (shot)", 25, 4000],
        ['Red Wine 750ml', 'Red Wine (glass)', 5, 15000],
    ];

    /** [number, type, nightly rate] at the lodge. */
    public const ROOMS = [
        ['101', 'Standard', 60000], ['102', 'Standard', 60000], ['103', 'Standard', 60000], ['104', 'Standard', 60000],
        ['201', 'Double', 80000], ['202', 'Double', 80000], ['203', 'Double', 80000],
        ['301', 'Deluxe', 120000], ['302', 'Deluxe', 120000], ['303', 'Deluxe', 120000],
        ['401', 'Family Suite', 150000],
    ];

    public const LODGE = 'KIGONGI';

    /** Kitchen stock each branch buys for itself: [heading, name, unit]. */
    public const KITCHEN = [
        ['Food', 'Rice', 'kg'], ['Food', 'Matooke', 'bunch'], ['Food', 'Posho', 'kg'],
        ['Food', 'Irish potatoes', 'kg'], ['Food', 'Beans', 'kg'], ['Food', 'Beef', 'kg'],
        ['Food', 'Chicken', 'piece'], ['Food', 'Goat meat', 'kg'], ['Food', 'Tilapia', 'piece'],
        ['Food', 'Eggs', 'tray'], ['Food', 'Milk', 'litre'], ['Food', 'Bread', 'loaf'],
        ['Food', 'Sugar', 'kg'], ['Food', 'Cooking oil', 'litre'], ['Food', 'Wheat flour', 'kg'],
        ['Spices & seasoning', 'Salt', 'kg'], ['Spices & seasoning', 'Royco', 'packet'],
        ['Spices & seasoning', 'Curry powder', 'packet'],
        ['Packaging & disposables', 'Takeaway boxes', 'piece'], ['Packaging & disposables', 'Serviettes', 'packet'],
        ['Cleaning', 'Soap', 'bar'], ['Cleaning', 'Detergent', 'kg'],
        ['Housekeeping', 'Toilet paper', 'roll'], ['Housekeeping', 'Bath soap', 'bar'],
        ['Fuel', 'Gas', 'cylinder'], ['Fuel', 'Charcoal', 'bag'],
    ];

    public function handle(): int
    {
        $stores = Store::where('is_active', true)->get()->keyBy(fn (Store $s) => strtoupper($s->code));
        if ($stores->isEmpty()) {
            $this->error('No branches yet: run the seeder first.');

            return self::FAILURE;
        }

        DB::transaction(function () use ($stores) {
            foreach (self::MENU as [$heading, $name, $unit, $price, $counted, $only]) {
                $this->menuItem($stores, $heading, $name, $unit, $price, $counted, $only);
            }
            foreach (self::PORTIONS as [$bottleName, $name, $portions, $price]) {
                $bottle = Item::where('name', $bottleName)->where('is_sellable', true)->first();
                if ($bottle) {
                    $only = collect(self::MENU)->firstWhere(1, $bottleName)[5];
                    $item = $this->menuItem($stores, 'Bar', $name, 'shot', $price, false, $only);
                    $item->update(['portion_of_item_id' => $bottle->id, 'portions_per_unit' => $portions]);
                }
            }

            if ($lodge = $stores[self::LODGE] ?? null) {
                foreach (self::ROOMS as [$number, $type, $rate]) {
                    Room::firstOrCreate(['store_id' => $lodge->id, 'number' => $number], ['type' => $type, 'rate' => $rate]);
                }
            }

            foreach (self::KITCHEN as [$heading, $name, $unit]) {
                $item = Item::where('name', $name)->where('is_sellable', false)->first()
                    ?? Item::create([
                        'name' => $name, 'unit' => $unit, 'category' => $heading,
                        'is_drink' => false, 'is_sellable' => false, 'tracks_stock' => true, 'is_active' => true,
                    ]);
                ItemStoreSetting::backfillForItem($item, 5);
            }
        });

        $this->info(count(self::MENU) + count(self::PORTIONS).' menu items, '.count(self::ROOMS).' rooms and '
            .count(self::KITCHEN).' kitchen items in place. Prices are SAMPLES: change them in the app.');

        return self::SUCCESS;
    }

    private function menuItem($stores, string $heading, string $name, string $unit, float $price, bool $counted, ?array $only): Item
    {
        $item = Item::where('name', $name)->where('is_sellable', true)->first();
        if ($item === null) {
            $item = Item::create([
                'name' => $name, 'unit' => $unit, 'is_active' => true, 'is_sellable' => true,
                'sell_category' => $heading,
                'is_drink' => in_array($heading, ['Drinks', 'Bar'], true),
                'tracks_stock' => $counted,
            ]);
            ItemStoreSetting::backfillForItem($item, $counted ? 6 : 0);
            if ($only !== null) {
                $sellers = collect($only)->map(fn ($c) => $stores[$c]->id ?? null)->filter();
                ItemStoreSetting::where('item_id', $item->id)->whereNotIn('store_id', $sellers)->update(['on_menu' => false]);
            }
        }
        DrinkPrice::firstOrCreate(
            ['item_id' => $item->id, 'store_id' => null, 'is_active' => true],
            ['price' => $price, 'effective_from' => now()->toDateString()],
        );

        return $item;
    }
}
