<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bus_routes', function (Blueprint $table) {
            $table->json('stop_details')->nullable()->after('stops');
        });
    }

    public function down(): void
    {
        Schema::table('bus_routes', function (Blueprint $table) {
            $table->dropColumn('stop_details');
        });
    }
};
