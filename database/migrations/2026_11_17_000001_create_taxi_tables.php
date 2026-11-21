<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('taxi_vehicle_types', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30)->unique();
            $table->string('name', 80);
            $table->string('description', 255)->nullable();
            $table->string('icon', 40)->default('local_taxi');
            $table->unsignedTinyInteger('capacity')->default(4);
            $table->bigInteger('base_fare')->default(0);
            $table->bigInteger('per_km_fare')->default(0);
            $table->bigInteger('per_minute_fare')->default(0);
            $table->bigInteger('minimum_fare')->default(0);
            $table->bigInteger('cancellation_fee')->default(0);
            $table->bigInteger('waiting_per_minute')->default(0);
            $table->unsignedSmallInteger('platform_fee_bps')->nullable();
            $table->string('currency', 3)->default('MMK');
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['is_active', 'sort_order']);
        });

        Schema::create('taxi_drivers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('status', 12)->default('pending');
            $table->boolean('online')->default(false);
            $table->foreignId('vehicle_type_id')->constrained('taxi_vehicle_types')->restrictOnDelete();
            $table->string('vehicle_make', 60);
            $table->string('vehicle_model', 60);
            $table->string('vehicle_color', 40);
            $table->unsignedSmallInteger('vehicle_year')->nullable();
            $table->string('plate_number', 30);
            $table->string('license_number', 60);
            $table->date('license_expiry')->nullable();
            $table->string('nrc_number', 60)->nullable();
            $table->string('service_area', 120)->nullable();
            $table->decimal('current_lat', 10, 7)->nullable();
            $table->decimal('current_lng', 10, 7)->nullable();
            $table->decimal('heading', 5, 2)->nullable();
            $table->decimal('accuracy', 8, 2)->nullable();
            $table->timestamp('location_updated_at')->nullable();
            $table->timestamp('last_online_at')->nullable();
            $table->decimal('rating_avg', 3, 2)->default(5);
            $table->unsignedInteger('ratings_count')->default(0);
            $table->unsignedInteger('completed_rides')->default(0);
            $table->unsignedInteger('cancelled_rides')->default(0);
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->timestamp('suspended_at')->nullable();
            $table->string('rejection_reason', 255)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['status', 'online']);
            $table->index(['vehicle_type_id', 'status', 'online']);
            $table->index(['current_lat', 'current_lng']);
        });

        Schema::create('taxi_quotes', function (Blueprint $table) {
            $table->id();
            $table->string('token', 40)->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('vehicle_type_id')->constrained('taxi_vehicle_types')->restrictOnDelete();
            $table->decimal('pickup_lat', 10, 7);
            $table->decimal('pickup_lng', 10, 7);
            $table->string('pickup_address', 255);
            $table->decimal('dropoff_lat', 10, 7);
            $table->decimal('dropoff_lng', 10, 7);
            $table->string('dropoff_address', 255);
            $table->decimal('distance_km', 8, 2);
            $table->unsignedSmallInteger('duration_minutes');
            $table->decimal('surge_multiplier', 4, 2)->default(1);
            $table->bigInteger('base_fare');
            $table->bigInteger('distance_fare');
            $table->bigInteger('time_fare');
            $table->bigInteger('minimum_adjustment')->default(0);
            $table->bigInteger('total_fare');
            $table->string('currency', 3)->default('MMK');
            $table->string('payment_method', 10)->default('cash');
            $table->timestamp('expires_at');
            $table->timestamps();

            $table->index(['user_id', 'expires_at']);
        });

        Schema::create('taxi_rides', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->foreignId('rider_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('driver_id')->nullable()->constrained('taxi_drivers')->nullOnDelete();
            $table->foreignId('vehicle_type_id')->constrained('taxi_vehicle_types')->restrictOnDelete();
            $table->foreignId('quote_id')->nullable()->constrained('taxi_quotes')->nullOnDelete();
            $table->string('status', 15)->default('searching');
            $table->string('payment_method', 10)->default('cash');
            $table->decimal('pickup_lat', 10, 7);
            $table->decimal('pickup_lng', 10, 7);
            $table->string('pickup_address', 255);
            $table->decimal('dropoff_lat', 10, 7);
            $table->decimal('dropoff_lng', 10, 7);
            $table->string('dropoff_address', 255);
            $table->decimal('distance_km', 8, 2);
            $table->unsignedSmallInteger('duration_minutes');
            $table->decimal('surge_multiplier', 4, 2)->default(1);
            $table->bigInteger('base_fare')->default(0);
            $table->bigInteger('distance_fare')->default(0);
            $table->bigInteger('time_fare')->default(0);
            $table->bigInteger('waiting_fare')->default(0);
            $table->bigInteger('estimated_fare');
            $table->bigInteger('final_fare')->nullable();
            $table->bigInteger('platform_fee')->default(0);
            $table->bigInteger('driver_earnings')->default(0);
            $table->bigInteger('cancellation_fee')->default(0);
            $table->string('currency', 3)->default('MMK');
            $table->string('notes', 255)->nullable();
            $table->timestamp('search_expires_at')->nullable();
            $table->timestamp('assigned_at')->nullable();
            $table->timestamp('arrived_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancelled_by', 10)->nullable();
            $table->string('cancellation_reason', 255)->nullable();
            $table->unsignedTinyInteger('rider_rating')->nullable();
            $table->unsignedTinyInteger('driver_rating')->nullable();
            $table->text('rider_review')->nullable();
            $table->text('driver_review')->nullable();
            $table->timestamp('rider_rated_at')->nullable();
            $table->timestamp('driver_rated_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['rider_id', 'status']);
            $table->index(['driver_id', 'status']);
            $table->index(['status', 'created_at']);
        });

        Schema::create('taxi_ride_offers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ride_id')->constrained('taxi_rides')->cascadeOnDelete();
            $table->foreignId('driver_id')->constrained('taxi_drivers')->cascadeOnDelete();
            $table->string('status', 10)->default('pending');
            $table->decimal('distance_km', 6, 2)->nullable();
            $table->unsignedSmallInteger('eta_minutes')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('responded_at')->nullable();
            $table->timestamps();

            $table->unique(['ride_id', 'driver_id']);
            $table->index(['driver_id', 'status', 'expires_at']);
        });

        Schema::create('taxi_ride_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ride_id')->constrained('taxi_rides')->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 30);
            $table->string('message', 255)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->json('data')->nullable();
            $table->timestamps();

            $table->index(['ride_id', 'id']);
        });

        Schema::create('taxi_saved_places', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('label', 60);
            $table->string('type', 20)->default('custom');
            $table->string('address', 255);
            $table->decimal('latitude', 10, 7);
            $table->decimal('longitude', 10, 7);
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('taxi_saved_places');
        Schema::dropIfExists('taxi_ride_events');
        Schema::dropIfExists('taxi_ride_offers');
        Schema::dropIfExists('taxi_rides');
        Schema::dropIfExists('taxi_quotes');
        Schema::dropIfExists('taxi_drivers');
        Schema::dropIfExists('taxi_vehicle_types');
    }
};
