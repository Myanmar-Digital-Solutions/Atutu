<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('moments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->text('body')->nullable();
            $table->string('media_path', 500)->nullable();
            $table->string('media_mime', 120)->nullable();
            $table->string('media_type', 20)->nullable();
            $table->bigInteger('media_size')->nullable();
            $table->unsignedInteger('media_width')->nullable();
            $table->unsignedInteger('media_height')->nullable();
            $table->string('visibility', 20)->default('everyone');
            $table->timestamp('expires_at')->nullable();
            $table->unsignedInteger('reactions_count')->default(0);
            $table->unsignedInteger('comments_count')->default(0);
            $table->unsignedInteger('views_count')->default(0);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['user_id', 'created_at']);
            $table->index(['visibility', 'created_at']);
            $table->index('expires_at');
        });

        Schema::create('moment_reactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('moment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type', 20)->default('like');
            $table->timestamps();

            $table->unique(['moment_id', 'user_id']);
        });

        Schema::create('moment_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('moment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained('moment_comments')->cascadeOnDelete();
            $table->string('body', 1000);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['moment_id', 'id']);
        });

        Schema::create('moment_views', function (Blueprint $table) {
            $table->id();
            $table->foreignId('moment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('viewed_at')->nullable();

            $table->unique(['moment_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('moment_views');
        Schema::dropIfExists('moment_comments');
        Schema::dropIfExists('moment_reactions');
        Schema::dropIfExists('moments');
    }
};
