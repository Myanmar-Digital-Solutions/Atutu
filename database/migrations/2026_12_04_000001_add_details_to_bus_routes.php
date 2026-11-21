<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bus_routes', function (Blueprint $table) {
            $table->unsignedInteger('fare')->nullable()->after('destination');
            $table->string('service_start', 5)->nullable()->after('fare');
            $table->string('service_end', 5)->nullable()->after('service_start');
            $table->json('stops')->nullable()->after('service_end');
            $table->text('notes')->nullable()->after('stops');
            $table->unique(
                ['line_number', 'origin', 'destination'],
                'bus_routes_line_termini_unique',
            );
        });
    }

    public function down(): void
    {
        Schema::table('bus_routes', function (Blueprint $table) {
            $table->dropUnique('bus_routes_line_termini_unique');
            $table->dropColumn(['fare', 'service_start', 'service_end', 'stops', 'notes']);
        });
    }
};
