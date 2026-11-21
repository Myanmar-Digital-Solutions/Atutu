<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A directory business points at the dining venue that owns its tables so the
 * profile page can reserve in-app instead of sending the member to the
 * restaurant's own website. Additive only: `booking_url`, `menu_url` and
 * `order_url` keep their data but no longer drive member actions.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('businesses') || ! Schema::hasTable('dining_venues')) {
            return;
        }

        if (Schema::hasColumn('businesses', 'dining_venue_id')) {
            return;
        }

        Schema::table('businesses', function (Blueprint $table): void {
            $table->foreignId('dining_venue_id')
                ->nullable()
                ->after('area_id')
                ->constrained('dining_venues')
                ->nullOnDelete();

            $table->index('dining_venue_id', 'businesses_dining_venue_idx');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('businesses', 'dining_venue_id')) {
            return;
        }

        Schema::table('businesses', function (Blueprint $table): void {
            $table->dropIndex('businesses_dining_venue_idx');
            $table->dropConstrainedForeignId('dining_venue_id');
        });
    }
};
