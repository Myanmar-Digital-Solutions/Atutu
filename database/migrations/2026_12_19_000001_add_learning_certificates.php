<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('courses', function (Blueprint $table) {
            $table->foreignId('business_id')
                ->nullable()
                ->after('user_id')
                ->constrained('businesses')
                ->nullOnDelete();

            $table->index(['business_id', 'is_published']);
        });

        Schema::create('course_certificates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('course_enrollment_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('course_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('issuer_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('business_id')->nullable()->constrained()->nullOnDelete();
            $table->string('certificate_number', 40)->unique();
            $table->string('verification_code', 24)->unique();
            $table->string('recipient_name', 160);
            $table->string('course_title', 160);
            $table->string('issuer_name', 160);
            $table->string('issuer_type', 20)->default('user');
            $table->string('category', 40)->nullable();
            $table->timestamp('issued_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('revocation_reason', 300)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'issued_at']);
            $table->index(['course_id', 'issued_at']);
            $table->index(['business_id', 'issued_at']);
        });

        Schema::create('job_application_certificates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_application_id')->constrained()->cascadeOnDelete();
            $table->foreignId('course_certificate_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(
                ['job_application_id', 'course_certificate_id'],
                'job_application_certificate_unique',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('job_application_certificates');
        Schema::dropIfExists('course_certificates');

        Schema::table('courses', function (Blueprint $table) {
            $table->dropIndex(['business_id', 'is_published']);
            $table->dropForeign(['business_id']);
            $table->dropColumn('business_id');
        });
    }
};
