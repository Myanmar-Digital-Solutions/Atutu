<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lost_found_posts', function (Blueprint $table) {
            $table->id();
            $table->string('number', 32)->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type', 12);
            $table->string('category', 32)->default('other');
            $table->string('title', 160);
            $table->text('description');
            $table->string('location_label', 200);
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->date('occurred_at')->nullable();
            $table->unsignedBigInteger('reward_amount')->default(0);
            $table->string('reward_currency', 3)->default('MMK');
            $table->timestamp('reward_escrowed_at')->nullable();
            $table->unsignedBigInteger('reward_escrow_transaction_id')->nullable();
            $table->timestamp('reward_released_at')->nullable();
            $table->timestamp('reward_refunded_at')->nullable();
            $table->string('status', 20)->default('open');
            $table->unsignedBigInteger('accepted_claim_id')->nullable();
            $table->string('photo_path', 500)->nullable();
            $table->string('contact_note', 255)->nullable();
            $table->unsignedInteger('views_count')->default(0);
            $table->unsignedInteger('claims_count')->default(0);
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['type', 'status', 'category']);
            $table->index(['status', 'expires_at']);
            $table->index(['user_id', 'status']);
            $table->index(['latitude', 'longitude']);
        });

        Schema::create('lost_found_claims', function (Blueprint $table) {
            $table->id();
            $table->foreignId('post_id')->constrained('lost_found_posts')->cascadeOnDelete();
            $table->foreignId('claimant_id')->constrained('users')->cascadeOnDelete();
            $table->string('status', 20)->default('pending');
            $table->text('message');
            $table->text('proof_note')->nullable();
            $table->string('contact_phone', 30)->nullable();
            $table->unsignedBigInteger('reward_amount')->default(0);
            $table->string('reward_currency', 3)->default('MMK');
            $table->timestamp('reward_escrowed_at')->nullable();
            $table->unsignedBigInteger('reward_escrow_transaction_id')->nullable();
            $table->timestamp('reward_released_at')->nullable();
            $table->unsignedBigInteger('payout_transaction_id')->nullable();
            $table->timestamp('reward_refunded_at')->nullable();
            $table->string('handover_code', 12)->nullable();
            $table->string('rejection_reason', 255)->nullable();
            $table->string('dispute_reason', 255)->nullable();
            $table->string('resolution_note', 255)->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->timestamp('withdrawn_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('disputed_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->unique(['post_id', 'claimant_id']);
            $table->index(['claimant_id', 'status']);
            $table->index(['status', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lost_found_claims');
        Schema::dropIfExists('lost_found_posts');
    }
};
