<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a branch runs besides its restaurant: hotel rooms and a bar. Each
 * turns on that part of the app for the branch.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            $table->boolean('has_rooms')->default(false)->after('sells');
            $table->boolean('has_bar')->default(false)->after('has_rooms');
        });
    }

    public function down(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            $table->dropColumn(['has_rooms', 'has_bar']);
        });
    }
};
