<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mingalarpar_market_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_id')->nullable()->constrained('mingalarpar_market_categories')->nullOnDelete();
            $table->string('slug', 140)->unique();
            $table->string('name', 120);
            $table->string('description', 500)->nullable();
            $table->string('icon', 80)->nullable();
            $table->string('image_url', 500)->nullable();
            $table->integer('position')->default(0);
            $table->boolean('is_featured')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['is_active', 'position'], 'mp_market_categories_active_idx');
            $table->index(['parent_id', 'position'], 'mp_market_categories_parent_idx');
        });

        Schema::create('mingalarpar_market_merchants', function (Blueprint $table) {
            $table->id();
            $table->string('public_id', 26)->unique();
            $table->foreignId('business_id')->nullable()->unique()->constrained('businesses')->nullOnDelete();
            $table->foreignId('owner_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 160);
            $table->string('slug', 180)->unique();
            $table->text('description')->nullable();
            $table->string('logo_url', 500)->nullable();
            $table->string('cover_url', 500)->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('email', 190)->nullable();
            $table->string('website', 255)->nullable();
            $table->string('status', 20)->default('pending');
            $table->string('verification_status', 20)->default('unverified');
            $table->string('review_note', 255)->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('suspended_at')->nullable();
            $table->boolean('is_featured')->default(false);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['status', 'is_featured'], 'mp_market_merchants_status_idx');
            $table->index('owner_user_id', 'mp_market_merchants_owner_idx');
        });

        Schema::create('mingalarpar_market_merchant_users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('mingalarpar_market_merchants')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('role', 20)->default('staff');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['merchant_id', 'user_id'], 'mp_market_merchant_users_unique');
            $table->index('user_id', 'mp_market_merchant_users_user_idx');
        });

        Schema::create('mingalarpar_market_locations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('mingalarpar_market_merchants')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('address', 255)->nullable();
            $table->string('city', 100)->nullable();
            $table->string('township', 100)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->string('phone', 30)->nullable();
            $table->boolean('is_primary')->default(false);
            $table->string('status', 20)->default('active');
            $table->timestamps();
            $table->softDeletes();

            $table->index(['merchant_id', 'status'], 'mp_market_locations_merchant_idx');
            $table->index(['latitude', 'longitude'], 'mp_market_locations_coords_idx');
        });

        Schema::create('mingalarpar_market_hours', function (Blueprint $table) {
            $table->id();
            $table->foreignId('location_id')->constrained('mingalarpar_market_locations')->cascadeOnDelete();
            $table->unsignedTinyInteger('day_of_week');
            $table->time('opens_at')->nullable();
            $table->time('closes_at')->nullable();
            $table->boolean('is_closed')->default(false);
            $table->timestamps();

            $table->unique(['location_id', 'day_of_week'], 'mp_market_hours_location_day_uq');
        });

        Schema::create('mingalarpar_market_offers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('mingalarpar_market_merchants')->cascadeOnDelete();
            $table->foreignId('category_id')->nullable()->constrained('mingalarpar_market_categories')->nullOnDelete();
            $table->string('title', 160);
            $table->string('slug', 190)->unique();
            $table->text('description')->nullable();
            $table->text('terms')->nullable();
            $table->string('discount_type', 20)->default('percent');
            $table->unsignedBigInteger('discount_value')->default(0);
            $table->bigInteger('original_price')->nullable();
            $table->bigInteger('discounted_price')->nullable();
            $table->bigInteger('max_discount')->nullable();
            $table->bigInteger('min_spend')->default(0);
            $table->string('redemption_method', 20)->default('qr');
            $table->unsignedInteger('max_redemptions')->nullable();
            $table->unsignedInteger('per_member_limit')->default(1);
            $table->boolean('requires_membership')->default(true);
            $table->unsignedTinyInteger('min_tier_rank')->default(0);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->string('status', 20)->default('draft');
            $table->string('review_note', 255)->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('is_featured')->default(false);
            $table->string('cover_url', 500)->nullable();
            $table->unsignedInteger('view_count')->default(0);
            $table->unsignedInteger('redemption_count')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['status', 'starts_at', 'ends_at'], 'mp_market_offers_window_idx');
            $table->index(['merchant_id', 'status'], 'mp_market_offers_merchant_idx');
            $table->index(['category_id', 'status'], 'mp_market_offers_category_idx');
            $table->index(['is_featured', 'status'], 'mp_market_offers_featured_idx');
            $table->index('discount_type', 'mp_market_offers_discount_idx');
        });

        Schema::create('mingalarpar_market_offer_locations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('offer_id')->constrained('mingalarpar_market_offers')->cascadeOnDelete();
            $table->foreignId('location_id')->constrained('mingalarpar_market_locations')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['offer_id', 'location_id'], 'mp_market_offer_locations_unique');
        });

        Schema::create('mingalarpar_market_offer_media', function (Blueprint $table) {
            $table->id();
            $table->foreignId('offer_id')->constrained('mingalarpar_market_offers')->cascadeOnDelete();
            $table->string('url', 500);
            $table->string('type', 20)->default('image');
            $table->string('alt', 160)->nullable();
            $table->integer('position')->default(0);
            $table->timestamps();

            $table->index(['offer_id', 'position'], 'mp_market_offer_media_offer_idx');
        });

        Schema::create('mingalarpar_market_redemptions', function (Blueprint $table) {
            $table->id();
            $table->char('reference', 26)->unique();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('merchant_id')->constrained('mingalarpar_market_merchants')->cascadeOnDelete();
            $table->foreignId('offer_id')->constrained('mingalarpar_market_offers')->cascadeOnDelete();
            $table->foreignId('location_id')->nullable()->constrained('mingalarpar_market_locations')->nullOnDelete();
            $table->string('tier_key', 20);
            $table->string('tier_name', 60);
            $table->unsignedInteger('sequence')->default(1);
            $table->string('status', 20)->default('active');
            $table->bigInteger('bill_amount')->nullable();
            $table->bigInteger('discount_amount')->default(0);
            $table->bigInteger('final_amount')->nullable();
            $table->char('currency', 3)->default('ATT');
            $table->char('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->foreignId('validated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('validated_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->string('void_reason', 255)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'offer_id', 'sequence'], 'mp_market_redemptions_user_offer_seq_uq');
            $table->index(['status', 'expires_at'], 'mp_market_redemptions_expiry_idx');
            $table->index(['merchant_id', 'status'], 'mp_market_redemptions_merchant_idx');
            $table->index(['user_id', 'status'], 'mp_market_redemptions_user_idx');
        });

        Schema::create('mingalarpar_market_coupons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('redemption_id')->unique()->constrained('mingalarpar_market_redemptions')->cascadeOnDelete();
            $table->foreignId('offer_id')->constrained('mingalarpar_market_offers')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('code', 20)->unique();
            $table->string('status', 20)->default('active');
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'expires_at'], 'mp_market_coupons_expiry_idx');
            $table->index(['user_id', 'status'], 'mp_market_coupons_user_idx');
        });

        Schema::create('mingalarpar_market_redemption_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('redemption_id')->constrained('mingalarpar_market_redemptions')->cascadeOnDelete();
            $table->string('event', 30);
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['redemption_id', 'id'], 'mp_market_redemption_events_idx');
            $table->index('event', 'mp_market_redemption_events_event_idx');
        });

        Schema::create('mingalarpar_market_favorites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('offer_id')->constrained('mingalarpar_market_offers')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'offer_id'], 'mp_market_favorites_unique');
            $table->index('offer_id', 'mp_market_favorites_offer_idx');
        });

        Schema::create('mingalarpar_market_savings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->bigInteger('lifetime_saved')->default(0);
            $table->timestamps();
        });

        Schema::create('mingalarpar_market_savings_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('redemption_id')->unique()->constrained('mingalarpar_market_redemptions')->cascadeOnDelete();
            $table->foreignId('merchant_id')->constrained('mingalarpar_market_merchants')->cascadeOnDelete();
            $table->foreignId('offer_id')->constrained('mingalarpar_market_offers')->cascadeOnDelete();
            $table->bigInteger('amount');
            $table->char('currency', 3)->default('ATT');
            $table->timestamp('occurred_at');
            $table->timestamps();

            $table->index(['user_id', 'occurred_at'], 'mp_market_savings_user_idx');
            $table->index(['merchant_id', 'occurred_at'], 'mp_market_savings_merchant_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mingalarpar_market_savings_transactions');
        Schema::dropIfExists('mingalarpar_market_savings');
        Schema::dropIfExists('mingalarpar_market_favorites');
        Schema::dropIfExists('mingalarpar_market_redemption_events');
        Schema::dropIfExists('mingalarpar_market_coupons');
        Schema::dropIfExists('mingalarpar_market_redemptions');
        Schema::dropIfExists('mingalarpar_market_offer_media');
        Schema::dropIfExists('mingalarpar_market_offer_locations');
        Schema::dropIfExists('mingalarpar_market_offers');
        Schema::dropIfExists('mingalarpar_market_hours');
        Schema::dropIfExists('mingalarpar_market_locations');
        Schema::dropIfExists('mingalarpar_market_merchant_users');
        Schema::dropIfExists('mingalarpar_market_merchants');
        Schema::dropIfExists('mingalarpar_market_categories');
    }
};
