<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('job_postings', function (Blueprint $table) {
            $table->json('skills')->nullable()->after('requirements');
            $table->timestamp('featured_until')->nullable()->after('is_featured');
            $table->timestamp('renewed_at')->nullable()->after('featured_until');
            $table->timestamp('expiry_reminder_sent_at')->nullable()->after('renewed_at');
            $table->unsignedInteger('views_count')->default(0)->after('expiry_reminder_sent_at');

            $table->index(['is_active', 'expires_at']);
        });

        Schema::table('job_applications', function (Blueprint $table) {
            $table->text('employer_notes')->nullable()->after('cover_letter');
            $table->timestamp('interview_at')->nullable()->after('employer_notes');
            $table->string('interview_mode', 20)->nullable()->after('interview_at');
            $table->string('interview_location', 160)->nullable()->after('interview_mode');
            $table->text('interview_notes')->nullable()->after('interview_location');
            $table->timestamp('status_changed_at')->nullable()->after('status');
            $table->timestamp('withdrawn_at')->nullable()->after('status_changed_at');

            $table->index(['status', 'created_at']);
        });

        Schema::create('saved_jobs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('job_posting_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'job_posting_id']);
            $table->index(['job_posting_id', 'created_at']);
        });

        Schema::create('job_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->json('categories')->nullable();
            $table->json('employment_types')->nullable();
            $table->string('keywords', 160)->nullable();
            $table->boolean('remote_only')->default(false);
            $table->boolean('enabled')->default(true);
            $table->timestamp('last_notified_at')->nullable();
            $table->timestamps();
        });

        Schema::create('job_application_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_application_id')->constrained()->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 20);
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20)->nullable();
            $table->text('message')->nullable();
            $table->timestamps();

            $table->index(['job_application_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('job_application_events');
        Schema::dropIfExists('job_alerts');
        Schema::dropIfExists('saved_jobs');

        Schema::table('job_applications', function (Blueprint $table) {
            $table->dropIndex(['status', 'created_at']);
            $table->dropColumn([
                'employer_notes',
                'interview_at',
                'interview_mode',
                'interview_location',
                'interview_notes',
                'status_changed_at',
                'withdrawn_at',
            ]);
        });

        Schema::table('job_postings', function (Blueprint $table) {
            $table->dropIndex(['is_active', 'expires_at']);
            $table->dropColumn([
                'skills',
                'featured_until',
                'renewed_at',
                'expiry_reminder_sent_at',
                'views_count',
            ]);
        });
    }
};
