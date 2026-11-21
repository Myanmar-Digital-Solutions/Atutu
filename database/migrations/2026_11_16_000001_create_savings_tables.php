<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('savings_plans', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name', 120);
            $table->string('description', 255)->nullable();
            $table->string('type', 10);
            $table->unsignedSmallInteger('term_days')->default(0);
            // Annual rate for flexi plans, total rate for the term on locked plans.
            $table->unsignedInteger('interest_bps')->default(0);
            $table->string('interest_basis', 10)->default('term');
            $table->bigInteger('min_amount')->default(1000);
            $table->bigInteger('max_amount')->nullable();
            $table->string('currency', 3)->default('ATT');
            $table->boolean('allow_early_withdrawal')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['is_active', 'sort_order']);
        });

        Schema::create('savings_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('number', 30)->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('savings_plan_id')->constrained()->restrictOnDelete();
            $table->string('name', 120)->nullable();
            $table->string('status', 12)->default('active');
            $table->bigInteger('principal')->default(0);
            $table->bigInteger('interest_accrued')->default(0);
            $table->bigInteger('interest_paid')->default(0);
            $table->bigInteger('total_deposited')->default(0);
            // Carries the sub-unit remainder of daily flexi interest.
            $table->unsignedBigInteger('interest_remainder')->default(0);
            // Snapshot of the plan at opening so later rate edits never rewrite history.
            $table->string('interest_basis', 10);
            $table->unsignedInteger('interest_bps');
            $table->unsignedSmallInteger('term_days')->default(0);
            $table->string('currency', 3)->default('ATT');
            $table->timestamp('opened_at');
            $table->timestamp('maturity_at')->nullable();
            $table->timestamp('last_accrued_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index(['status', 'maturity_at']);
        });

        Schema::create('savings_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('savings_account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type', 12);
            $table->bigInteger('amount');
            $table->bigInteger('balance_after');
            $table->string('description', 255)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['savings_account_id', 'id']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('savings_transactions');
        Schema::dropIfExists('savings_accounts');
        Schema::dropIfExists('savings_plans');
    }
};
