<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('taxi_vehicle_types', function (Blueprint $table) {
            // Optional per-km rate for the flat "kilometre" fare mode.
            $table->bigInteger('kilometre_fare')->nullable()->after('per_km_fare');
        });
    }

    public function down(): void
    {
        Schema::table('taxi_vehicle_types', function (Blueprint $table) {
            $table->dropColumn('kilometre_fare');
        });
    }
};
