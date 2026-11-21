<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A football night, a boxing card and a UFC pay-per-view are watched by far more
 * people on a phone than in the stadium, and none of them is an "event" somebody
 * buys a seat for. They are a schedule: a kickoff time, two named sides and a
 * broadcaster who owns the camera.
 *
 * So the fixture lives on its own row instead of being squeezed into `booking_events`.
 * The feed is never re-hosted here — `feed_url` points at the broadcaster's existing
 * page (a YouTube or Facebook live stream, or an HLS playlist they already serve),
 * because Atutu has no rights to a match it did not film. What this table does own is
 * the door: `access` records whether a match is open to everyone or only to members,
 * and `booking_event_id` keeps a watch-party or a ticketed hall tied to the one night
 * that already sells tickets for it.
 *
 * `live_view_events` exists because "how many people are watching right now" is the
 * number a sports hub is judged on, and a counter nobody can audit is not a number.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('live_matches', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 180)->unique();
            $table->string('title', 200);
            $table->string('title_myanmar', 200)->nullable();
            $table->string('sport', 30)->default('other');
            $table->string('competition', 160)->nullable();
            $table->string('stage', 160)->nullable();
            $table->string('contestant_a', 160)->nullable();
            $table->string('contestant_b', 160)->nullable();
            $table->unsignedSmallInteger('score_a')->nullable();
            $table->unsignedSmallInteger('score_b')->nullable();
            $table->string('result_note', 200)->nullable();
            $table->string('venue', 180)->nullable();
            $table->string('city', 120)->nullable();
            $table->string('timezone', 64)->default('Asia/Yangon');
            $table->dateTime('starts_at');
            $table->dateTime('ends_at')->nullable();
            $table->string('feed_url', 500)->nullable();
            $table->string('feed_kind', 20)->nullable();
            $table->string('broadcaster_name', 160)->nullable();
            $table->string('replay_url', 500)->nullable();
            $table->string('access', 20)->default('free');
            $table->foreignId('booking_event_id')->nullable()->constrained('booking_events')->nullOnDelete();
            $table->string('cover_image_url', 500)->nullable();
            $table->string('status', 20)->default('draft');
            $table->boolean('is_featured')->default(false);
            // Denormalised so a busy schedule page renders without counting the ledger.
            $table->unsignedBigInteger('views_count')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['status', 'starts_at'], 'live_matches_air_index');
            $table->index(['sport', 'status', 'starts_at'], 'live_matches_sport_index');
            $table->index(['status', 'is_featured', 'starts_at'], 'live_matches_feature_index');
            $table->index('booking_event_id', 'live_matches_event_index');
        });

        Schema::create('live_view_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('live_match_id')->constrained('live_matches')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('ip_hash', 64)->nullable();
            $table->string('kind', 10)->default('watch');
            $table->timestamps();

            $table->index(['live_match_id', 'created_at'], 'live_view_events_watch_index');
            $table->index(['live_match_id', 'user_id', 'kind', 'created_at'], 'live_view_events_dedupe_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('live_view_events');
        Schema::dropIfExists('live_matches');
    }
};
