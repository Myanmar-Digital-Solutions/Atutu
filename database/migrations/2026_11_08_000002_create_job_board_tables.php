<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('job_postings', function (Blueprint $table) {
            $table->id();
            $table->string('title', 160);
            $table->string('slug', 180)->unique();
            $table->string('company', 160);
            $table->string('category', 40)->default('other');
            $table->string('location', 120)->nullable();
            $table->string('employment_type', 30)->default('full_time');
            $table->text('description')->nullable();
            $table->text('requirements')->nullable();
            $table->unsignedBigInteger('salary_min')->nullable();
            $table->unsignedBigInteger('salary_max')->nullable();
            $table->string('currency', 3)->default('MMK');
            $table->boolean('is_remote')->default(false);
            $table->string('contact_email', 160)->nullable();
            $table->string('contact_phone', 40)->nullable();
            $table->string('apply_url', 500)->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->boolean('is_featured')->default(false);
            $table->boolean('is_active')->default(true);
            $table->integer('position')->default(0);
            $table->timestamps();

            $table->index(['is_active', 'position']);
            $table->index(['is_active', 'category']);
            $table->index(['is_active', 'is_featured']);
        });

        Schema::create('job_applications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_posting_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->text('cover_letter')->nullable();
            $table->string('status', 20)->default('submitted');
            $table->timestamps();

            $table->unique(['job_posting_id', 'user_id']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('job_applications');
        Schema::dropIfExists('job_postings');
    }
};
