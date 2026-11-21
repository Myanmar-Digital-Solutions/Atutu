<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pointbid_gamification_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('game_type', 20);
            $table->string('outcome', 20);
            $table->string('subject_type', 60);
            $table->unsignedBigInteger('subject_id');
            $table->integer('points')->default(0);
            $table->unsignedInteger('streak')->default(0);
            $table->string('source_key', 120)->unique();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['user_id', 'created_at']);
            $table->index(['subject_type', 'subject_id']);
        });

        Schema::create('pointbid_gamification_stats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->bigInteger('score')->default(0);
            $table->unsignedInteger('wins')->default(0);
            $table->unsignedInteger('losses')->default(0);
            $table->unsignedInteger('prediction_wins')->default(0);
            $table->unsignedInteger('prediction_losses')->default(0);
            $table->unsignedInteger('auction_wins')->default(0);
            $table->unsignedInteger('auction_losses')->default(0);
            $table->unsignedInteger('current_streak')->default(0);
            $table->unsignedInteger('best_streak')->default(0);
            $table->string('last_outcome', 20)->nullable();
            $table->timestamp('last_played_at')->nullable();
            $table->timestamps();

            $table->index(['score', 'wins']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pointbid_gamification_stats');
        Schema::dropIfExists('pointbid_gamification_events');
    }
};
