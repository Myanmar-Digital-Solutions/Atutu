<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Share links attribute a job application to the person (or team) that
 * brought it. A confirmed hire pays a referral reward through the wallet
 * ledger; `job_share_rewards` is the idempotency and audit record.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('job_shares')) {
            Schema::create('job_shares', function (Blueprint $table): void {
                $table->id();
                $table->char('uuid', 26)->unique();
                $table->foreignId('job_posting_id')->constrained('job_postings')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->foreignId('team_id')->nullable()->constrained('job_teams')->nullOnDelete();
                $table->string('channel', 20)->nullable();
                $table->string('note', 280)->nullable();
                $table->unsignedInteger('clicks_count')->default(0);
                $table->unsignedInteger('applications_count')->default(0);
                $table->unsignedInteger('hires_count')->default(0);
                $table->timestamps();

                $table->index(['job_posting_id', 'user_id']);
                $table->index(['user_id', 'created_at']);
                $table->index(['team_id', 'created_at']);
            });
        }

        if (! Schema::hasTable('job_share_rewards')) {
            Schema::create('job_share_rewards', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('job_share_id')->constrained('job_shares')->cascadeOnDelete();
                $table->foreignId('job_application_id')->constrained('job_applications')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->string('role', 20);
                $table->unsignedBigInteger('amount');
                $table->char('currency', 3)->default('ATT');
                $table->string('status', 20)->default('paid');
                $table->foreignId('wallet_transaction_id')->nullable()->constrained('wallet_transactions')->nullOnDelete();
                $table->timestamp('paid_at')->nullable();
                $table->timestamps();

                $table->unique(['job_application_id', 'user_id']);
                $table->index(['user_id', 'paid_at']);
                $table->index(['job_share_id', 'paid_at']);
            });
        }

        if (Schema::hasTable('job_applications') && ! Schema::hasColumn('job_applications', 'job_share_id')) {
            Schema::table('job_applications', function (Blueprint $table): void {
                $table->foreignId('job_share_id')
                    ->nullable()
                    ->after('user_id')
                    ->constrained('job_shares')
                    ->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('job_applications', 'job_share_id')) {
            Schema::table('job_applications', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('job_share_id');
            });
        }

        Schema::dropIfExists('job_share_rewards');
        Schema::dropIfExists('job_shares');
    }
};
