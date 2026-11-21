<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The candidate side of the board: a LinkedIn-style profile (headline, work
 * history, education, resume) plus the recent-view trail that powers the
 * "recommended for you" feed and employer viewer insights.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('job_candidate_profiles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('headline', 140)->nullable();
            $table->string('location', 120)->nullable();
            $table->text('about')->nullable();
            $table->json('skills')->nullable();
            $table->json('links')->nullable();
            $table->string('resume_path', 500)->nullable();
            $table->string('resume_name', 160)->nullable();
            $table->timestamp('resume_uploaded_at')->nullable();
            $table->boolean('open_to_work')->default(false);
            $table->json('open_to_categories')->nullable();
            $table->json('open_to_types')->nullable();
            $table->json('open_to_workplaces')->nullable();
            $table->unsignedBigInteger('salary_expectation_min')->nullable();
            $table->unsignedBigInteger('salary_expectation_max')->nullable();
            $table->string('currency', 3)->default('MMK');
            $table->boolean('is_discoverable')->default(true);
            $table->timestamps();

            $table->index(['open_to_work', 'is_discoverable']);
        });

        Schema::create('job_candidate_experiences', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('job_candidate_profile_id')->constrained()->cascadeOnDelete();
            $table->string('title', 140);
            $table->string('company', 160);
            $table->foreignId('job_company_id')->nullable()->constrained()->nullOnDelete();
            $table->string('location', 120)->nullable();
            $table->date('starts_at');
            $table->date('ends_at')->nullable();
            $table->boolean('is_current')->default(false);
            $table->text('description')->nullable();
            $table->timestamps();

            // Explicit name: the auto-generated one exceeds MySQL's 64-char identifier limit.
            $table->index(['job_candidate_profile_id', 'starts_at'], 'job_cand_exp_profile_starts_at_index');
            $table->index(['job_company_id']);
        });

        Schema::create('job_candidate_educations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('job_candidate_profile_id')->constrained()->cascadeOnDelete();
            $table->string('school', 160);
            $table->string('degree', 120)->nullable();
            $table->string('field', 140)->nullable();
            $table->unsignedSmallInteger('start_year')->nullable();
            $table->unsignedSmallInteger('end_year')->nullable();
            $table->text('description')->nullable();
            $table->timestamps();

            $table->index(['job_candidate_profile_id', 'end_year']);
        });

        Schema::create('job_recent_views', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('job_posting_id')->constrained()->cascadeOnDelete();
            $table->timestamp('viewed_at');
            $table->timestamps();

            $table->unique(['user_id', 'job_posting_id']);
            $table->index(['job_posting_id', 'viewed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('job_recent_views');
        Schema::dropIfExists('job_candidate_educations');
        Schema::dropIfExists('job_candidate_experiences');
        Schema::dropIfExists('job_candidate_profiles');
    }
};
