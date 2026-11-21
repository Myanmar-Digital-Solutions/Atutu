<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Employer screening ("kickoff") questions, the answers an applicant gives with
 * an easy application, and saved searches with an optional notify switch.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('job_screening_questions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('job_posting_id')->constrained()->cascadeOnDelete();
            $table->string('prompt', 200);
            $table->string('type', 20)->default('text');
            $table->json('options')->nullable();
            $table->boolean('required')->default(true);
            $table->unsignedTinyInteger('position')->default(0);
            $table->timestamps();

            $table->index(['job_posting_id', 'position']);
        });

        Schema::create('job_application_answers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('job_application_id')->constrained()->cascadeOnDelete();
            $table->foreignId('job_screening_question_id')->nullable()->constrained()->nullOnDelete();
            $table->string('prompt', 200);
            $table->string('type', 20)->default('text');
            $table->string('answer', 500)->nullable();
            $table->timestamps();

            $table->index(['job_application_id', 'id']);
        });

        Schema::create('job_saved_searches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('label', 120)->nullable();
            $table->char('signature', 64);
            $table->json('filters');
            $table->boolean('notify')->default(false);
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('last_notified_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'signature']);
            $table->index(['notify', 'last_notified_at']);
        });

        Schema::table('job_applications', function (Blueprint $table): void {
            $table->string('applied_via', 20)->default('manual')->after('status');
            $table->string('resume_path', 500)->nullable()->after('applied_via');
            $table->string('resume_name', 160)->nullable()->after('resume_path');
            $table->json('profile_snapshot')->nullable()->after('resume_name');
            $table->json('tags')->nullable()->after('profile_snapshot');
            $table->unsignedTinyInteger('rating')->nullable()->after('tags');

            $table->index(['job_posting_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('job_applications', function (Blueprint $table): void {
            $table->dropIndex(['job_posting_id', 'status']);
            $table->dropColumn(['applied_via', 'resume_path', 'resume_name', 'profile_snapshot', 'tags', 'rating']);
        });

        Schema::dropIfExists('job_saved_searches');
        Schema::dropIfExists('job_application_answers');
        Schema::dropIfExists('job_screening_questions');
    }
};
