<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The second screen needs a wall, not just a player. Tagging a moment with the event
 * it was posted from puts the crowd's photos and clips beside the broadcast instead
 * of scattering them through the general feed, which is what a live audience actually
 * looks for while the show is on.
 *
 * The column is nullable and nulls on delete: a moment outlives the event it was
 * tagged to, and nobody expects a cancelled concert to take their photos with it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('moments', 'booking_event_id')) {
            return;
        }

        Schema::table('moments', function (Blueprint $table): void {
            $table->foreignId('booking_event_id')->nullable()->after('user_id')
                ->constrained('booking_events')->nullOnDelete();

            $table->index(['booking_event_id', 'id'], 'moments_event_wall_index');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('moments', 'booking_event_id')) {
            return;
        }

        Schema::table('moments', function (Blueprint $table): void {
            $table->dropIndex('moments_event_wall_index');
            $table->dropConstrainedForeignId('booking_event_id');
        });
    }
};
