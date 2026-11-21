<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A short is a vertical clip a member films and publishes themselves — the TikTok,
 * Reels and YouTube Shorts habit, but inside Atutu, where the clip can point straight
 * at the shop, the artist or the taxi it is about.
 *
 * The clip is stored the way Moments stores its media (a path on a configured disk,
 * streamed back through an endpoint that re-checks who is asking), and the counters are
 * denormalised for the same reason every feed does it: a swipeable list cannot afford
 * a COUNT per card.
 *
 * `short_view_events` is the audit trail behind `views_count`, and `completed` is what
 * makes a recommendation honest: a clip everybody skips after two seconds is not
 * trending however many times it was opened. `hidden_at` is moderation, not the
 * creator's own delete, so a removed clip can be restored with its counters intact.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shorts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('caption', 500)->nullable();
            $table->string('topic', 60)->nullable();
            $table->json('tags')->nullable();
            $table->string('video_path', 500);
            $table->string('video_mime', 120)->nullable();
            $table->unsignedBigInteger('video_size')->nullable();
            $table->unsignedSmallInteger('duration_seconds')->nullable();
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->string('poster_path', 500)->nullable();
            $table->string('visibility', 20)->default('public');
            $table->boolean('allow_comments')->default(true);
            $table->unsignedBigInteger('views_count')->default(0);
            $table->unsignedBigInteger('likes_count')->default(0);
            $table->unsignedBigInteger('comments_count')->default(0);
            $table->unsignedBigInteger('shares_count')->default(0);
            $table->boolean('is_featured')->default(false);
            $table->timestamp('hidden_at')->nullable();
            $table->string('hidden_reason', 200)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['visibility', 'id'], 'shorts_feed_index');
            $table->index(['user_id', 'id'], 'shorts_creator_index');
            $table->index(['topic', 'visibility', 'id'], 'shorts_topic_index');
            $table->index(['is_featured', 'id'], 'shorts_featured_index');
            $table->index('hidden_at', 'shorts_hidden_index');
        });

        Schema::create('short_likes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('short_id')->constrained('shorts')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['short_id', 'user_id'], 'short_likes_unique');
            $table->index(['user_id', 'short_id'], 'short_likes_member_index');
        });

        Schema::create('short_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('short_id')->constrained('shorts')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->text('body');
            $table->timestamps();
            $table->softDeletes();

            $table->index(['short_id', 'id'], 'short_comments_thread_index');
            $table->index(['user_id', 'created_at'], 'short_comments_member_index');
        });

        Schema::create('short_follows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('follower_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('followed_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['follower_id', 'followed_id'], 'short_follows_unique');
            $table->index(['followed_id', 'id'], 'short_follows_creator_index');
        });

        Schema::create('short_view_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('short_id')->constrained('shorts')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('ip_hash', 64)->nullable();
            $table->boolean('completed')->default(false);
            $table->timestamps();

            $table->index(['short_id', 'created_at'], 'short_view_events_time_index');
            $table->index(['short_id', 'user_id', 'created_at'], 'short_view_events_dedupe_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('short_view_events');
        Schema::dropIfExists('short_follows');
        Schema::dropIfExists('short_comments');
        Schema::dropIfExists('short_likes');
        Schema::dropIfExists('shorts');
    }
};
