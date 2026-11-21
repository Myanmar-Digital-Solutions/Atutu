<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('code', 24)->unique();
            $table->string('courier', 30);
            $table->string('courier_name', 80);
            $table->string('service', 24);
            $table->string('service_label', 40);
            $table->string('status', 30)->default('confirmed');
            $table->string('pickup_name', 120);
            $table->string('pickup_phone', 32);
            $table->string('pickup_address', 255);
            $table->decimal('pickup_lat', 10, 7)->nullable();
            $table->decimal('pickup_lng', 10, 7)->nullable();
            $table->string('dropoff_name', 120);
            $table->string('dropoff_phone', 32);
            $table->string('dropoff_address', 255);
            $table->decimal('dropoff_lat', 10, 7)->nullable();
            $table->decimal('dropoff_lng', 10, 7)->nullable();
            $table->string('parcel_type', 24);
            $table->string('size', 16);
            $table->decimal('weight_kg', 6, 2)->default(1);
            $table->unsignedBigInteger('declared_value')->default(0);
            $table->decimal('distance_km', 8, 2)->default(0);
            $table->unsignedBigInteger('fee');
            $table->string('currency', 8)->default('MMK');
            $table->string('payment_method', 20)->default('cash');
            $table->text('notes')->nullable();
            $table->timestamp('estimated_delivery_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index('status');
        });

        Schema::create('delivery_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('delivery_id')->constrained()->cascadeOnDelete();
            $table->string('status', 30);
            $table->string('label', 120);
            $table->text('note')->nullable();
            $table->timestamp('occurred_at');
            $table->timestamps();

            $table->index(['delivery_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_events');
        Schema::dropIfExists('deliveries');
    }
};
