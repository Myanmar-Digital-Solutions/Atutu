<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('taxi_rides', function (Blueprint $table) {
            $table->decimal('actual_distance_km', 10, 3)->nullable();
            $table->unsignedSmallInteger('actual_duration_minutes')->nullable();
            $table->string('fare_basis', 12)->default('estimate');
            $table->unsignedInteger('tracked_points')->default(0);
        });

        Schema::create('taxi_ride_track_points', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ride_id')->constrained('taxi_rides')->cascadeOnDelete();
            $table->foreignId('driver_id')->nullable()->constrained('taxi_drivers')->nullOnDelete();
            $table->unsignedInteger('sequence');
            $table->decimal('latitude', 10, 7);
            $table->decimal('longitude', 10, 7);
            $table->decimal('heading', 5, 2)->nullable();
            $table->decimal('speed_kph', 6, 2)->nullable();
            $table->decimal('accuracy', 8, 2)->nullable();
            $table->decimal('segment_km', 8, 3)->default(0);
            $table->decimal('cumulative_km', 10, 3)->default(0);
            $table->timestamp('recorded_at');
            $table->timestamps();

            $table->unique(['ride_id', 'sequence']);
            $table->index(['ride_id', 'recorded_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('taxi_ride_track_points');

        Schema::table('taxi_rides', function (Blueprint $table) {
            $table->dropColumn([
                'actual_distance_km',
                'actual_duration_minutes',
                'fare_basis',
                'tracked_points',
            ]);
        });
    }
};
