<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hotel: rooms, bookings, and each guest's folio (room nights, charges
 * such as meals put on the room, and payments).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rooms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained('stores');
            $table->string('number', 20);
            $table->string('type', 50)->default('Standard');
            $table->decimal('rate', 12, 2);
            $table->boolean('is_active')->default(true);
            $table->string('notes', 255)->nullable();
            $table->timestamps();
            $table->unique(['store_id', 'number']);
        });

        Schema::create('bookings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained('stores');
            $table->foreignId('room_id')->constrained('rooms');
            $table->string('guest_name', 150);
            $table->string('guest_phone', 30)->nullable();
            $table->string('guest_id_number', 50)->nullable();
            $table->unsignedTinyInteger('guests')->default(1);
            $table->date('check_in_date');
            $table->date('check_out_date');
            // The nightly rate agreed, kept even if the room's rate changes.
            $table->decimal('rate', 12, 2);
            $table->enum('status', ['reserved', 'checked_in', 'checked_out', 'cancelled'])->default('reserved');
            $table->timestamp('checked_in_at')->nullable();
            $table->timestamp('checked_out_at')->nullable();
            $table->string('notes', 500)->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->foreignId('created_by')->constrained('users');
            $table->timestamps();
            $table->index(['room_id', 'status']);
            $table->index(['store_id', 'check_in_date']);
        });

        Schema::create('booking_charges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('booking_id')->constrained('bookings');
            // room: the nights; sale: a meal or drinks put on the room; other: laundry...
            $table->enum('type', ['room', 'sale', 'other']);
            $table->string('description', 255);
            $table->decimal('amount', 12, 2);
            $table->foreignId('sale_id')->nullable()->constrained('sales');
            $table->foreignId('recorded_by')->constrained('users');
            $table->timestamp('voided_at')->nullable();
            $table->timestamps();
        });

        Schema::create('booking_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('booking_id')->constrained('bookings');
            $table->decimal('amount', 12, 2);
            $table->enum('method', ['cash', 'momo', 'airtel', 'card', 'bank']);
            $table->string('note', 255)->nullable();
            $table->foreignId('recorded_by')->constrained('users');
            $table->timestamp('paid_at');
            $table->timestamps();
        });

        // A meal or drinks charged to a guest's room.
        Schema::table('sales', function (Blueprint $table) {
            $table->enum('payment_method', ['cash', 'momo', 'airtel', 'account', 'lpo', 'room'])->change();
            $table->foreignId('booking_id')->nullable()->after('customer_lpo_id')->constrained('bookings');
        });
    }

    public function down(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->dropConstrainedForeignId('booking_id');
            $table->enum('payment_method', ['cash', 'momo', 'airtel', 'account', 'lpo'])->change();
        });
        Schema::dropIfExists('booking_payments');
        Schema::dropIfExists('booking_charges');
        Schema::dropIfExists('bookings');
        Schema::dropIfExists('rooms');
    }
};
