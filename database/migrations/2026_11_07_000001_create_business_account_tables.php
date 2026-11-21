<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_plans', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('slug', 140)->unique();
            $table->string('description', 500)->nullable();
            $table->bigInteger('price');
            $table->string('currency', 3)->default('MMK');
            $table->unsignedInteger('duration_days')->default(30);
            $table->unsignedInteger('max_products')->nullable();
            $table->unsignedInteger('broadcast_monthly_limit')->default(0);
            $table->boolean('verified_badge')->default(false);
            $table->boolean('analytics')->default(false);
            $table->unsignedInteger('channel_slots')->default(0);
            $table->json('perks')->nullable();
            $table->integer('position')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['is_active', 'position']);
        });

        Schema::create('business_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('vendor_id')->constrained()->cascadeOnDelete();
            $table->foreignId('business_plan_id')->constrained()->cascadeOnDelete();
            $table->string('status', 20)->default('active');
            $table->bigInteger('price_paid')->default(0);
            $table->string('currency', 3)->default('MMK');
            $table->foreignId('payment_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->index(['vendor_id', 'status']);
            $table->index(['status', 'ends_at']);
        });

        Schema::create('business_addons', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('slug', 140)->unique();
            $table->string('description', 500)->nullable();
            $table->bigInteger('price');
            $table->string('currency', 3)->default('MMK');
            $table->unsignedInteger('duration_days')->default(30);
            $table->string('effect_key', 40);
            $table->integer('effect_value')->default(1);
            $table->json('perks')->nullable();
            $table->integer('position')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['is_active', 'position']);
        });

        Schema::create('business_addon_purchases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('vendor_id')->constrained()->cascadeOnDelete();
            $table->foreignId('business_addon_id')->constrained()->cascadeOnDelete();
            $table->string('status', 20)->default('active');
            $table->bigInteger('price_paid')->default(0);
            $table->string('currency', 3)->default('MMK');
            $table->foreignId('payment_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->index(['vendor_id', 'status']);
            $table->index(['status', 'ends_at']);
        });

        Schema::create('business_broadcasts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vendor_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('title', 160);
            $table->string('body', 500);
            $table->unsignedInteger('audience_count')->default(0);
            $table->unsignedInteger('sent_count')->default(0);
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->index(['vendor_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_broadcasts');
        Schema::dropIfExists('business_addon_purchases');
        Schema::dropIfExists('business_addons');
        Schema::dropIfExists('business_subscriptions');
        Schema::dropIfExists('business_plans');
    }
};
