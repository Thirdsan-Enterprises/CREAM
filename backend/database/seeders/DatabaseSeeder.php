<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Seeds a fresh database for the client this server is for (APP_BRAND):
 * its branches, the owner account and its starting setup.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(match (config('app.brand')) {
            'moonrays' => MoonRaysSeeder::class,
            default => CreamSeeder::class,
        });
    }
}
