<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('taxi_fixed_routes', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name', 120);
            $table->foreignId('vehicle_type_id')->nullable()->constrained('taxi_vehicle_types')->nullOnDelete();
            $table->decimal('pickup_lat', 10, 7);
            $table->decimal('pickup_lng', 10, 7);
            $table->string('pickup_address', 255);
            $table->unsignedInteger('pickup_radius_m')->default(1000);
            $table->decimal('dropoff_lat', 10, 7);
            $table->decimal('dropoff_lng', 10, 7);
            $table->string('dropoff_address', 255);
            $table->unsignedInteger('dropoff_radius_m')->default(1000);
            $table->bigInteger('fare');
            $table->string('currency', 3)->default('MMK');
            $table->boolean('bidirectional')->default(true);
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['is_active', 'sort_order']);
        });

        Schema::table('taxi_vehicle_types', function (Blueprint $table) {
            $table->json('fare_modes')->nullable();
            $table->string('default_fare_mode', 12)->default('metered');
            $table->bigInteger('luggage_fee')->default(0);
            $table->unsignedSmallInteger('night_surcharge_bps')->nullable();
        });

        Schema::table('taxi_quotes', function (Blueprint $table) {
            $table->string('fare_mode', 12)->default('metered');
            $table->foreignId('fixed_route_id')->nullable()->constrained('taxi_fixed_routes')->nullOnDelete();
            $table->json('stops')->nullable();
            $table->timestamp('scheduled_at')->nullable();
            $table->boolean('has_luggage')->default(false);
            $table->bigInteger('offered_fare')->nullable();
            $table->bigInteger('night_surcharge')->default(0);
            $table->bigInteger('weather_surcharge')->default(0);
            $table->bigInteger('luggage_fee')->default(0);
            $table->bigInteger('fare_min')->nullable();
            $table->bigInteger('fare_max')->nullable();

            $table->index(['fare_mode', 'expires_at']);
        });

        Schema::table('taxi_rides', function (Blueprint $table) {
            $table->string('fare_mode', 12)->default('metered');
            $table->foreignId('fixed_route_id')->nullable()->constrained('taxi_fixed_routes')->nullOnDelete();
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('scheduled_dispatch_at')->nullable();
            $table->bigInteger('offered_fare')->nullable();
            $table->bigInteger('agreed_fare')->nullable();
            $table->bigInteger('night_surcharge')->default(0);
            $table->bigInteger('weather_surcharge')->default(0);
            $table->bigInteger('luggage_fee')->default(0);
            $table->bigInteger('toll_fee')->default(0);
            $table->bigInteger('parking_fee')->default(0);
            $table->bigInteger('surcharge_total')->default(0);
            $table->bigInteger('tip_amount')->default(0);
            $table->bigInteger('fare_min')->nullable();
            $table->bigInteger('fare_max')->nullable();
            $table->string('payment_reference', 80)->nullable();
            $table->timestamp('payment_confirmed_at')->nullable();

            $table->index(['status', 'scheduled_dispatch_at']);
            $table->index(['rider_id', 'tip_amount']);
        });

        Schema::create('taxi_ride_stops', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ride_id')->constrained('taxi_rides')->cascadeOnDelete();
            $table->unsignedTinyInteger('sequence');
            $table->decimal('latitude', 10, 7);
            $table->decimal('longitude', 10, 7);
            $table->string('address', 255);
            $table->string('status', 12)->default('pending');
            $table->timestamp('arrived_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->unique(['ride_id', 'sequence']);
        });

        Schema::create('taxi_ride_counters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ride_id')->constrained('taxi_rides')->cascadeOnDelete();
            $table->foreignId('driver_id')->constrained('taxi_drivers')->cascadeOnDelete();
            $table->foreignId('offer_id')->nullable()->constrained('taxi_ride_offers')->nullOnDelete();
            $table->bigInteger('amount');
            $table->string('currency', 3)->default('MMK');
            $table->string('status', 12)->default('pending');
            $table->timestamp('expires_at');
            $table->timestamp('responded_at')->nullable();
            $table->timestamps();

            $table->index(['ride_id', 'status', 'expires_at']);
            $table->index(['driver_id', 'status']);
        });

        Schema::table('taxi_drivers', function (Blueprint $table) {
            $table->decimal('destination_lat', 10, 7)->nullable();
            $table->decimal('destination_lng', 10, 7)->nullable();
            $table->string('destination_address', 255)->nullable();
            $table->timestamp('destination_expires_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('taxi_drivers', function (Blueprint $table) {
            $table->dropColumn([
                'destination_lat',
                'destination_lng',
                'destination_address',
                'destination_expires_at',
            ]);
        });

        Schema::dropIfExists('taxi_ride_counters');
        Schema::dropIfExists('taxi_ride_stops');

        Schema::table('taxi_rides', function (Blueprint $table) {
            $table->dropForeign(['fixed_route_id']);
            $table->dropIndex(['status', 'scheduled_dispatch_at']);
            $table->dropIndex(['rider_id', 'tip_amount']);
            $table->dropColumn([
                'fare_mode',
                'fixed_route_id',
                'scheduled_at',
                'scheduled_dispatch_at',
                'offered_fare',
                'agreed_fare',
                'night_surcharge',
                'weather_surcharge',
                'luggage_fee',
                'toll_fee',
                'parking_fee',
                'surcharge_total',
                'tip_amount',
                'fare_min',
                'fare_max',
                'payment_reference',
                'payment_confirmed_at',
            ]);
        });

        Schema::table('taxi_quotes', function (Blueprint $table) {
            $table->dropForeign(['fixed_route_id']);
            $table->dropIndex(['fare_mode', 'expires_at']);
            $table->dropColumn([
                'fare_mode',
                'fixed_route_id',
                'stops',
                'scheduled_at',
                'has_luggage',
                'offered_fare',
                'night_surcharge',
                'weather_surcharge',
                'luggage_fee',
                'fare_min',
                'fare_max',
            ]);
        });

        Schema::table('taxi_vehicle_types', function (Blueprint $table) {
            $table->dropColumn([
                'fare_modes',
                'default_fare_mode',
                'luggage_fee',
                'night_surcharge_bps',
            ]);
        });

        Schema::dropIfExists('taxi_fixed_routes');
    }
};
