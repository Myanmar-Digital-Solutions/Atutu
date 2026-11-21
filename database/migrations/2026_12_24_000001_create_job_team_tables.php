<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Work crews: a user creates a team, members join with an invite code and
 * jobs can be shared into the team feed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('job_teams')) {
            return;
        }

        Schema::create('job_teams', function (Blueprint $table): void {
            $table->id();
            $table->char('uuid', 26)->unique();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('profession', 60);
            $table->text('description')->nullable();
            $table->string('invite_code', 12)->unique();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['is_active', 'profession']);
            $table->index(['is_active', 'created_at']);
        });

        Schema::create('job_team_members', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained('job_teams')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role', 10)->default('member');
            $table->string('status', 10)->default('active');
            $table->timestamp('joined_at')->nullable();
            $table->timestamps();

            $table->unique(['team_id', 'user_id']);
            $table->index(['user_id', 'status']);
            $table->index(['team_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('job_team_members');
        Schema::dropIfExists('job_teams');
    }
};
