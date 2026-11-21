<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('taxi_vehicle_types', function (Blueprint $table) {
            // Distance tiers: kilometres beyond the threshold use the long-distance rate.
            $table->decimal('long_distance_after_km', 6, 2)->default(0);
            $table->bigInteger('long_distance_per_km_fare')->default(0);
            // Hard cap on the metered fare portion. 0 disables the cap.
            $table->bigInteger('max_fare')->default(0);
            // Per-type override of the platform peak-hour surcharge.
            $table->unsignedSmallInteger('peak_surcharge_bps')->nullable();
        });

        Schema::table('taxi_quotes', function (Blueprint $table) {
            $table->bigInteger('peak_surcharge')->default(0);
        });

        Schema::table('taxi_rides', function (Blueprint $table) {
            $table->bigInteger('peak_surcharge')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('taxi_rides', function (Blueprint $table) {
            $table->dropColumn('peak_surcharge');
        });

        Schema::table('taxi_quotes', function (Blueprint $table) {
            $table->dropColumn('peak_surcharge');
        });

        Schema::table('taxi_vehicle_types', function (Blueprint $table) {
            $table->dropColumn([
                'long_distance_after_km',
                'long_distance_per_km_fare',
                'max_fare',
                'peak_surcharge_bps',
            ]);
        });
    }
};
