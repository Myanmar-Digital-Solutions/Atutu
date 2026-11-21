<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pointbid_disputes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pointbid_private_transaction_id')
                ->constrained('pointbid_private_transactions')
                ->cascadeOnDelete();
            $table->foreignId('marketplace_listing_id')->constrained()->cascadeOnDelete();
            $table->foreignId('opener_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('respondent_id')->constrained('users')->cascadeOnDelete();
            $table->string('opener_role', 10);
            $table->string('reason', 40);
            $table->text('description');
            $table->unsignedBigInteger('amount_claimed')->nullable();
            $table->string('status', 20)->default('open');
            $table->string('resolution', 30)->nullable();
            $table->text('resolution_note')->nullable();
            $table->unsignedBigInteger('refund_amount')->nullable();
            $table->unsignedBigInteger('seller_amount')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['pointbid_private_transaction_id', 'status']);
            $table->index(['opener_id', 'status']);
            $table->index(['respondent_id', 'status']);
            $table->index(['status', 'created_at']);
        });

        Schema::create('pointbid_dispute_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pointbid_dispute_id')
                ->constrained('pointbid_disputes')
                ->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->text('body');
            $table->boolean('internal')->default(false);
            $table->timestamps();

            $table->index(['pointbid_dispute_id', 'internal']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pointbid_dispute_messages');
        Schema::dropIfExists('pointbid_disputes');
    }
};
