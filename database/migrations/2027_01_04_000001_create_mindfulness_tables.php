<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mindfulness_items', function (Blueprint $table) {
            $table->id();
            $table->string('type', 16);
            $table->string('slug', 120)->unique();
            $table->string('title', 180);
            $table->string('title_myanmar', 220)->nullable();
            $table->string('teacher', 120)->nullable();
            $table->string('narrator', 120)->nullable();
            $table->text('description')->nullable();
            $table->string('topic', 60)->default('general');
            $table->string('language', 8)->default('my');
            $table->string('cover_path')->nullable();
            $table->string('media_path')->nullable();
            $table->string('media_mime', 100)->nullable();
            $table->unsignedBigInteger('media_size')->default(0);
            $table->unsignedInteger('duration_seconds')->default(0);
            $table->unsignedInteger('page_count')->default(0);
            $table->boolean('is_featured')->default(false);
            $table->boolean('is_published')->default(false);
            $table->timestamp('published_at')->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->unsignedInteger('play_count')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['type', 'is_published', 'position']);
            $table->index(['is_published', 'is_featured']);
            $table->index(['topic', 'is_published']);
        });

        Schema::create('mindfulness_paded_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->uuid('client_uuid');
            $table->unsignedSmallInteger('beads_per_round')->default(108);
            $table->unsignedSmallInteger('target_rounds')->default(1);
            $table->unsignedSmallInteger('completed_rounds')->default(0);
            $table->unsignedInteger('bead_count')->default(0);
            $table->unsignedInteger('duration_seconds')->default(0);
            $table->boolean('is_completed')->default(false);
            $table->string('note', 255)->nullable();
            $table->timestamp('started_at');
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'client_uuid']);
            $table->index(['user_id', 'started_at']);
            $table->index(['user_id', 'is_completed']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mindfulness_paded_sessions');
        Schema::dropIfExists('mindfulness_items');
    }
};
