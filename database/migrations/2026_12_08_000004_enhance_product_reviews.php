<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('product_reviews', 'images')) {
            Schema::table('product_reviews', function (Blueprint $table) {
                $table->json('images')->nullable()->after('comment');
            });
        }

        if (! Schema::hasTable('product_review_votes')) {
            Schema::create('product_review_votes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('product_review_id')->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->timestamps();

                $table->unique(['product_review_id', 'user_id']);
            });
        }

        if (! Schema::hasTable('product_review_reports')) {
            Schema::create('product_review_reports', function (Blueprint $table) {
                $table->id();
                $table->foreignId('product_review_id')->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->string('reason', 40);
                $table->string('note', 500)->nullable();
                $table->string('status', 20)->default('pending');
                $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('resolved_at')->nullable();
                $table->timestamps();

                $table->unique(['product_review_id', 'user_id']);
                $table->index(['status', 'id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('product_review_reports');
        Schema::dropIfExists('product_review_votes');

        if (Schema::hasColumn('product_reviews', 'images')) {
            Schema::table('product_reviews', function (Blueprint $table) {
                $table->dropColumn('images');
            });
        }
    }
};
