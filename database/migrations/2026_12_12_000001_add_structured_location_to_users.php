<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->text('location_lat')->nullable()->after('location');
            $table->text('location_lng')->nullable()->after('location_lat');
            $table->text('location_city')->nullable()->after('location_lng');
            $table->timestamp('location_updated_at')->nullable()->after('location_city');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['location_lat', 'location_lng', 'location_city', 'location_updated_at']);
        });
    }
};
