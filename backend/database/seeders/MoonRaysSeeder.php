<?php

namespace Database\Seeders;

use App\Models\PlatePrice;
use App\Models\Store;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Moon Rays Hotel & Restaurants: four branches. Safe to run again.
 *
 * Kabale Kigongi is the procurement (main) branch until the client
 * confirms; the owner changes it in Settings > Branches. The menu and
 * prices are loaded once the client sends them.
 */
class MoonRaysSeeder extends Seeder
{
    /** [code, name, main, rooms, bar] */
    public const BRANCHES = [
        ['KIGONGI', 'Kabale Kigongi', true, true, false],
        ['POLICE', 'Opposite Police', false, false, false],
        ['KISORO', 'Kisoro', false, false, false],
        ['NTINDA', 'Kampala Ntinda', false, false, true],
    ];

    public function run(): void
    {
        foreach (self::BRANCHES as [$code, $name, $main, $rooms, $bar]) {
            Store::firstOrCreate(['code' => $code], [
                'name' => $name,
                // Every branch sells; the main one also buys for the others.
                'is_main' => $main && ! Store::where('is_main', true)->exists(),
                'sells' => true,
                'has_rooms' => $rooms,
                'has_bar' => $bar,
                'is_active' => true,
            ]);
        }

        // Created directly, not with a factory: faker is not installed in
        // production (composer install --no-dev).
        User::firstOrCreate(['phone' => '0700000000'], [
            'name' => 'Owner',
            'email' => null,
            'password' => 'password',
            'role' => User::ROLE_ADMIN,
            'store_id' => null,
            'is_active' => true,
        ]);

        // A plate price must exist; the real prices come with the menu.
        if (! PlatePrice::query()->exists()) {
            PlatePrice::create([
                'store_id' => null,
                'price' => 20000,
                'effective_from' => now()->toDateString(),
                'is_active' => true,
            ]);
        }
    }
}
