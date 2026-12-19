<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Moments had no view tracking of any kind: the client renders a viewer count on
 * the author's own posts and a "who saw this" sheet, and neither had anywhere to
 * read from, so both stayed permanently hidden.
 *
 * One row per viewer keeps the count honest when the same member reopens a post
 * while `viewed_at` still moves, which is what orders the sheet newest-first.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('moments', function (Blueprint $table): void {
            $table->unsignedInteger('views_count')->default(0)->after('comments_count');
        });

        Schema::create('moment_views', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('moment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('viewed_at')->useCurrent();
            $table->timestamps();

            $table->unique(['moment_id', 'user_id']);
            $table->index(['moment_id', 'viewed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('moment_views');

        Schema::table('moments', function (Blueprint $table): void {
            $table->dropColumn('views_count');
        });
    }
};
