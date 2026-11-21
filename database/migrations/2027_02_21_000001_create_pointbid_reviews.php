<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pointbid_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pointbid_private_transaction_id')
                ->constrained('pointbid_private_transactions')
                ->cascadeOnDelete();
            $table->foreignId('marketplace_listing_id')->constrained()->cascadeOnDelete();
            $table->foreignId('reviewer_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('reviewee_id')->constrained('users')->cascadeOnDelete();
            $table->string('reviewer_role', 10);
            $table->unsignedTinyInteger('rating');
            $table->text('comment')->nullable();
            $table->string('visibility', 12)->default('published');
            $table->foreignId('hidden_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('hidden_at')->nullable();
            $table->timestamps();

            $table->unique(
                ['pointbid_private_transaction_id', 'reviewer_id'],
                'pointbid_reviews_transaction_reviewer_unique',
            );
            $table->index(['reviewee_id', 'visibility']);
            $table->index(['marketplace_listing_id', 'visibility']);
            $table->index(['reviewer_id', 'visibility']);
        });

        Schema::create('pointbid_trust_scores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('deals')->default(0);
            $table->unsignedInteger('rating_count')->default(0);
            $table->decimal('average_rating', 3, 2)->default(0);
            $table->unsignedInteger('positive_count')->default(0);
            $table->unsignedInteger('negative_count')->default(0);
            $table->unsignedInteger('open_disputes')->default(0);
            $table->unsignedInteger('lost_disputes')->default(0);
            $table->unsignedTinyInteger('score')->default(50);
            $table->timestamp('recalculated_at')->nullable();
            $table->timestamps();

            $table->index('score');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pointbid_trust_scores');
        Schema::dropIfExists('pointbid_reviews');
    }
};
