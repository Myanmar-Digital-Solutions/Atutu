<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mindfulness_meditation_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->uuid('client_uuid');
            $table->string('meditation_type', 32);
            $table->foreignId('item_id')->nullable()->constrained('mindfulness_items')->nullOnDelete();
            $table->unsignedInteger('duration_seconds')->default(0);
            $table->boolean('is_completed')->default(false);
            $table->string('mood_note', 255)->nullable();
            $table->timestamp('started_at');
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'client_uuid']);
            $table->index(['user_id', 'started_at']);
            $table->index(['user_id', 'meditation_type']);
        });

        Schema::create('mindfulness_ai_conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('title', 150)->nullable();
            $table->timestamp('last_message_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'last_message_at']);
        });

        Schema::create('mindfulness_ai_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained('mindfulness_ai_conversations')->cascadeOnDelete();
            $table->string('role', 12);
            $table->text('content');
            $table->string('language', 8)->default('my');
            $table->json('citations')->nullable();
            $table->boolean('is_saved')->default(false);
            $table->string('feedback', 12)->nullable();
            $table->timestamps();

            $table->index(['conversation_id', 'created_at']);
            $table->index(['is_saved', 'created_at']);
        });

        Schema::create('mindfulness_monk_questions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->text('question');
            $table->text('answer')->nullable();
            $table->foreignId('answered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('answered_at')->nullable();
            $table->string('status', 12)->default('pending');
            $table->boolean('is_public')->default(false);
            $table->string('category', 60)->default('general');
            $table->timestamps();

            $table->index(['status', 'is_public']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mindfulness_monk_questions');
        Schema::dropIfExists('mindfulness_ai_messages');
        Schema::dropIfExists('mindfulness_ai_conversations');
        Schema::dropIfExists('mindfulness_meditation_sessions');
    }
};
