<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The bar: spirits sold by the bottle and by the shot from one stock, and
 * open tabs that collect rounds and are paid at the end.
 */
return new class extends Migration
{
    public function up(): void
    {
        // A shot is sold from the bottle's stock: 1/portions_per_unit of it.
        Schema::table('items', function (Blueprint $table) {
            $table->foreignId('portion_of_item_id')->nullable()->after('daily_stock')->constrained('items');
            $table->unsignedSmallInteger('portions_per_unit')->nullable()->after('portion_of_item_id');
        });

        // A shot is 1/25 of a bottle: two decimal places are not enough.
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->decimal('qty', 14, 4)->change();
        });

        Schema::create('tabs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained('stores');
            // "Table 4", "John (VIP)"
            $table->string('label', 100);
            $table->foreignId('opened_by')->constrained('users');
            $table->timestamp('opened_at');
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('sale_id')->nullable()->constrained('sales');
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->timestamps();
            $table->index(['store_id', 'closed_at']);
        });

        Schema::create('tab_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tab_id')->constrained('tabs');
            $table->enum('item_type', ['plate', 'drink', 'item']);
            $table->foreignId('item_id')->nullable()->constrained('items');
            $table->decimal('qty', 12, 2);
            $table->decimal('unit_price', 12, 2);
            $table->decimal('line_total', 12, 2);
            $table->foreignId('added_by')->constrained('users');
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users');
            $table->string('void_reason', 500)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tab_items');
        Schema::dropIfExists('tabs');
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->decimal('qty', 12, 2)->change();
        });
        Schema::table('items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('portion_of_item_id');
            $table->dropColumn('portions_per_unit');
        });
    }
};
