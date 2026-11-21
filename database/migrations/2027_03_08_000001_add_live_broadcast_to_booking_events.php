<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An awards night, a concert or a festival is now watched by far more people on a
 * phone than inside the hall, so the event row has to carry the broadcast itself and
 * not only the ticket.
 *
 * The stream is never re-hosted here: `live_stream_url` points at the broadcaster's
 * existing feed (a YouTube or Facebook live page, or an HLS playlist they already
 * serve). Atutu's job is to decide who may see it — `live_access` records that deal,
 * because an "exclusive live broadcaster" clause is worthless if every ticket holder
 * can paste the link to anyone.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('booking_events', 'live_stream_url')) {
            return;
        }

        Schema::table('booking_events', function (Blueprint $table): void {
            $table->string('live_stream_url', 500)->nullable()->after('terms');
            $table->string('live_stream_kind', 20)->nullable()->after('live_stream_url');
            $table->string('broadcaster_name', 160)->nullable()->after('live_stream_kind');
            $table->dateTime('live_starts_at')->nullable()->after('broadcaster_name');
            $table->dateTime('live_ends_at')->nullable()->after('live_starts_at');
            $table->string('live_access', 20)->default('free')->after('live_ends_at');
            $table->boolean('live_chat_enabled')->default(true)->after('live_access');
            $table->string('live_replay_url', 500)->nullable()->after('live_chat_enabled');

            $table->index(['status', 'live_starts_at'], 'booking_events_live_window_index');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('booking_events', 'live_stream_url')) {
            return;
        }

        Schema::table('booking_events', function (Blueprint $table): void {
            $table->dropIndex('booking_events_live_window_index');
            $table->dropColumn([
                'live_stream_url',
                'live_stream_kind',
                'broadcaster_name',
                'live_starts_at',
                'live_ends_at',
                'live_access',
                'live_chat_enabled',
                'live_replay_url',
            ]);
        });
    }
};
