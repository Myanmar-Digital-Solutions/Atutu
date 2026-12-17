<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Myanmar's browser games are made here, played here, and hosted somewhere else:
 * OpenTaxi's terms forbid putting the game up on another site, and Mingalar Town
 * forbids reusing its art. So Atutu does not ship a single playable byte. What it
 * owns is the shelf — a verified catalogue, the door a member walks through, and a
 * scoreboard worth arguing about.
 *
 * `games` is that shelf. `play_url` is the maker's own address and the only place a
 * player ever goes; `attribution` and `terms_url` record who made the game and under
 * what licence it is being pointed at, because a hub that links out owes the reader
 * the source. The heritage rows — chinlone, sittuyin — have no URL to send anybody
 * to, so they carry the rules instead and are marked `kind = physical`.
 *
 * `game_sessions` answers "how many people are in this game right now" with evidence
 * rather than a client's assertion, the same way `live_view_events` backs the sports
 * hub's viewer count.
 *
 * `game_scores` is deliberately a *claim*. Atutu cannot see inside somebody else's
 * game, so a number a member types in is only worth ATT once a human has looked at
 * it: `status`, `reviewed_by` and `reward_points` are what keep a leaderboard honest
 * and stop a rewards budget being farmed by whoever types the biggest figure first.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('games', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 180)->unique();
            $table->string('name', 200);
            $table->string('name_myanmar', 200)->nullable();
            $table->string('tagline', 200)->nullable();
            $table->string('tagline_myanmar', 200)->nullable();
            $table->text('description')->nullable();
            $table->text('description_myanmar')->nullable();

            // Who made it, and where the maker asks to be reached — a link-out hub is
            // a favour, and the credit line is how it is paid.
            $table->string('publisher', 160)->nullable();
            $table->string('publisher_url', 500)->nullable();
            $table->string('attribution', 500)->nullable();
            $table->string('terms_url', 500)->nullable();

            $table->string('kind', 20)->default('playable');
            $table->string('genre', 40)->default('casual');
            $table->string('play_url', 500)->nullable();
            $table->string('android_url', 500)->nullable();
            $table->string('ios_url', 500)->nullable();
            $table->string('cover_image_url', 500)->nullable();
            $table->json('platforms')->nullable();
            $table->json('languages')->nullable();
            $table->string('controls', 200)->nullable();
            $table->string('age_rating', 10)->nullable();
            $table->unsignedSmallInteger('released_year')->nullable();
            $table->string('origin_country', 2)->default('MM');
            $table->boolean('is_multiplayer')->default(false);

            // A scoreboard needs to know which way a number is good: fewer fines, more
            // XP. Without it the leaderboard sorts a fast lap the wrong way round.
            $table->string('score_metric', 60)->nullable();
            $table->string('score_label', 80)->nullable();
            $table->string('score_unit', 40)->nullable();
            $table->boolean('higher_is_better')->default(true);
            $table->unsignedSmallInteger('min_play_seconds')->default(0);

            $table->string('status', 20)->default('draft');
            $table->boolean('is_featured')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            // Denormalised so a busy shelf renders without counting the ledger.
            $table->unsignedBigInteger('plays_count')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['status', 'sort_order'], 'games_shelf_index');
            $table->index(['genre', 'status'], 'games_genre_index');
            $table->index(['status', 'is_featured', 'sort_order'], 'games_feature_index');
        });

        Schema::create('game_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('game_id')->constrained('games')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('ip_hash', 64)->nullable();
            $table->string('source', 20)->default('web');
            $table->timestamps();

            $table->index(['game_id', 'created_at'], 'game_sessions_played_index');
            $table->index(['game_id', 'user_id', 'created_at'], 'game_sessions_dedupe_index');
        });

        Schema::create('game_scores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('game_id')->constrained('games')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('game_session_id')->nullable()->constrained('game_sessions')->nullOnDelete();
            $table->string('metric', 60);
            $table->decimal('value', 14, 3);
            $table->string('display', 120)->nullable();
            $table->string('evidence_url', 500)->nullable();
            $table->string('note', 200)->nullable();
            $table->string('status', 20)->default('pending');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 200)->nullable();
            $table->unsignedInteger('reward_points')->default(0);
            $table->timestamps();

            $table->index(['game_id', 'metric', 'status', 'value'], 'game_scores_board_index');
            $table->index(['user_id', 'game_id', 'status'], 'game_scores_mine_index');
            $table->index(['status', 'created_at'], 'game_scores_queue_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('game_scores');
        Schema::dropIfExists('game_sessions');
        Schema::dropIfExists('games');
    }
};
