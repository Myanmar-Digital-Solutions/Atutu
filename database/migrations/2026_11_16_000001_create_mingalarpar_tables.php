<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mingalarpar_tiers', function (Blueprint $table) {
            $table->id();
            $table->string('key', 20)->unique();
            $table->string('name', 60);
            $table->unsignedSmallInteger('rank')->default(0);
            $table->string('color', 9)->default('#9CA3AF');
            $table->unsignedTinyInteger('discount_percent')->default(0);
            $table->bigInteger('max_discount')->nullable();
            $table->bigInteger('min_spend')->default(0);
            $table->unsignedInteger('monthly_usage_limit')->nullable();
            $table->bigInteger('yearly_price')->default(0);
            $table->string('currency', 3)->default('MMK');
            $table->json('perks')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['is_active', 'rank']);
        });

        Schema::create('mingalarpar_offers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tier_id')->constrained('mingalarpar_tiers');
            $table->string('name', 120);
            $table->string('slug', 140)->unique();
            $table->string('description', 500)->nullable();
            $table->string('kind', 20)->default('standard');
            $table->bigInteger('price')->default(0);
            $table->string('currency', 3)->default('MMK');
            $table->unsignedInteger('duration_days')->default(365);
            $table->unsignedTinyInteger('bonus_discount_percent')->default(0);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->unsignedInteger('quota')->nullable();
            $table->unsignedInteger('per_user_limit')->default(1);
            $table->string('image_url', 500)->nullable();
            $table->text('terms')->nullable();
            $table->integer('position')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['is_active', 'kind', 'position']);
            $table->index(['starts_at', 'ends_at']);
        });

        Schema::create('mingalarpar_cards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('offer_id')->constrained('mingalarpar_offers');
            $table->foreignId('tier_id')->constrained('mingalarpar_tiers');
            $table->string('card_number', 32)->unique();
            $table->string('status', 20)->default('active');
            $table->bigInteger('price_paid')->default(0);
            $table->string('currency', 3)->default('ATT');
            $table->foreignId('payment_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('granted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('last_redeemed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 255)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index(['status', 'expires_at']);
            $table->index('offer_id');
        });

        Schema::create('mingalarpar_partners', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('status', 20)->default('active');
            $table->json('tier_discounts')->nullable();
            $table->bigInteger('max_discount')->nullable();
            $table->bigInteger('min_spend')->nullable();
            $table->unsignedInteger('monthly_limit_per_user')->nullable();
            $table->unsignedInteger('daily_limit_per_user')->nullable()->default(1);
            $table->string('note', 500)->nullable();
            $table->timestamp('joined_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['is_active', 'status']);
        });

        Schema::create('mingalarpar_redemptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('card_id')->nullable()->constrained('mingalarpar_cards')->nullOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('business_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('partner_id')->nullable()->constrained('mingalarpar_partners')->nullOnDelete();
            $table->foreignId('offer_id')->nullable()->constrained('mingalarpar_offers')->nullOnDelete();
            $table->string('tier_key', 20);
            $table->string('tier_name', 60);
            $table->bigInteger('bill_amount');
            $table->unsignedTinyInteger('base_discount_percent')->default(0);
            $table->unsignedTinyInteger('bonus_discount_percent')->default(0);
            $table->unsignedTinyInteger('discount_percent')->default(0);
            $table->bigInteger('discount_amount');
            $table->bigInteger('final_amount');
            $table->string('status', 20)->default('confirmed');
            $table->foreignId('verified_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('note', 255)->nullable();
            $table->timestamp('redeemed_at');
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('void_reason', 255)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'redeemed_at']);
            $table->index(['business_id', 'redeemed_at']);
            $table->index(['card_id', 'redeemed_at']);
            $table->index(['status', 'redeemed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mingalarpar_redemptions');
        Schema::dropIfExists('mingalarpar_partners');
        Schema::dropIfExists('mingalarpar_cards');
        Schema::dropIfExists('mingalarpar_offers');
        Schema::dropIfExists('mingalarpar_tiers');
    }
};
