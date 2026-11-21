<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dhamma articles are short readable teachings — an excerpt on the card, the
 * full text in `description`. The counters exist so the article carousel can
 * show real engagement without counting rows on every read, and the two tables
 * behind them make "like" and "comment" repeatable per person rather than
 * decorative.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('mindfulness_items')) {
            return;
        }

        if (! Schema::hasColumn('mindfulness_items', 'excerpt')) {
            Schema::table('mindfulness_items', function (Blueprint $table): void {
                $table->string('excerpt', 280)->nullable()->after('source_url');
                $table->unsignedInteger('likes_count')->default(0)->after('play_count');
                $table->unsignedInteger('comment_count')->default(0)->after('likes_count');
            });
        }

        if (! Schema::hasTable('mindfulness_item_likes')) {
            Schema::create('mindfulness_item_likes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('item_id')->constrained('mindfulness_items')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->timestamps();

                $table->unique(['item_id', 'user_id']);
                $table->index(['user_id', 'item_id']);
            });
        }

        if (! Schema::hasTable('mindfulness_item_comments')) {
            Schema::create('mindfulness_item_comments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('item_id')->constrained('mindfulness_items')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->text('body');
                $table->timestamps();

                $table->index(['item_id', 'created_at']);
                $table->index(['user_id', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('mindfulness_item_comments');
        Schema::dropIfExists('mindfulness_item_likes');

        if (! Schema::hasColumn('mindfulness_items', 'excerpt')) {
            return;
        }

        Schema::table('mindfulness_items', function (Blueprint $table): void {
            $table->dropColumn(['excerpt', 'likes_count', 'comment_count']);
        });
    }
};
