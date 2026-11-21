<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LinkedIn-style company pages. Postings keep their free-text `company` name so
 * older rows stay readable, and `job_company_id` is resolved (or created) from
 * that name whenever a posting is published.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('job_companies', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 160);
            $table->string('slug', 180)->unique();
            $table->string('tagline', 180)->nullable();
            $table->text('description')->nullable();
            $table->string('logo_path', 500)->nullable();
            $table->string('cover_path', 500)->nullable();
            $table->string('website_url', 500)->nullable();
            $table->string('industry', 60)->nullable();
            $table->string('company_size', 30)->default('unknown');
            $table->string('headquarters', 120)->nullable();
            $table->unsignedSmallInteger('founded_year')->nullable();
            $table->json('specialties')->nullable();
            $table->foreignId('business_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['is_active', 'name']);
            $table->index(['is_active', 'industry']);
        });

        Schema::create('job_company_follows', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('job_company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->boolean('notify')->default(true);
            $table->timestamp('last_notified_at')->nullable();
            $table->timestamps();

            $table->unique(['job_company_id', 'user_id']);
            $table->index(['user_id', 'created_at']);
        });

        Schema::table('job_postings', function (Blueprint $table): void {
            $table->foreignId('job_company_id')->nullable()->after('company')
                ->constrained('job_companies')->nullOnDelete();
            $table->string('workplace_type', 20)->default('onsite')->after('is_remote');
            $table->string('seniority_level', 30)->nullable()->after('workplace_type');
            $table->boolean('easy_apply')->default(false)->after('seniority_level');
            $table->boolean('resume_required')->default(false)->after('easy_apply');

            $table->index(['is_active', 'job_company_id']);
            $table->index(['is_active', 'workplace_type']);
            $table->index(['is_active', 'seniority_level']);
        });
    }

    public function down(): void
    {
        Schema::table('job_postings', function (Blueprint $table): void {
            $table->dropIndex(['is_active', 'seniority_level']);
            $table->dropIndex(['is_active', 'workplace_type']);
            $table->dropIndex(['is_active', 'job_company_id']);
            $table->dropConstrainedForeignId('job_company_id');
            $table->dropColumn([
                'workplace_type',
                'seniority_level',
                'easy_apply',
                'resume_required',
                'applicants_viewed_count',
            ]);
        });

        Schema::dropIfExists('job_company_follows');
        Schema::dropIfExists('job_companies');
    }
};
