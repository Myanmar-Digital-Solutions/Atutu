<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bill_providers', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 40)->unique();
            $table->string('name', 120);
            // mobile, internet, electricity or water.
            $table->string('category', 20);
            $table->string('description', 255)->nullable();
            $table->string('icon', 40)->default('receipt');
            $table->string('color', 7)->default('#2F7FE0');
            $table->string('account_label', 40)->default('Account number');
            $table->string('account_hint', 160)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['category', 'is_active', 'sort_order']);
        });

        Schema::create('bill_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bill_provider_id')->constrained()->cascadeOnDelete();
            $table->string('sku', 60)->unique();
            $table->string('name', 120);
            // topup or data.
            $table->string('type', 12);
            $table->bigInteger('amount');
            $table->unsignedSmallInteger('validity_days')->nullable();
            $table->string('description', 255)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['bill_provider_id', 'type', 'is_active']);
        });

        Schema::create('bill_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('bill_provider_id')->constrained()->cascadeOnDelete();
            $table->string('account_number', 32);
            $table->string('nickname', 80)->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'bill_provider_id', 'account_number']);
            $table->index(['user_id', 'last_used_at']);
        });

        Schema::create('bill_payments', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 32)->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('bill_provider_id')->constrained()->restrictOnDelete();
            $table->foreignId('bill_product_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('bill_account_id')->nullable()->constrained()->nullOnDelete();
            // topup, data or bill.
            $table->string('kind', 12);
            $table->string('account_number', 32);
            $table->string('customer_name', 120)->nullable();
            $table->bigInteger('amount');
            $table->bigInteger('fee')->default(0);
            $table->bigInteger('total');
            $table->string('currency', 3)->default('ATT');
            $table->string('status', 12)->default('paid');
            $table->foreignId('wallet_transaction_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('paid_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'id']);
            $table->index(['user_id', 'bill_provider_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bill_payments');
        Schema::dropIfExists('bill_accounts');
        Schema::dropIfExists('bill_products');
        Schema::dropIfExists('bill_providers');
    }
};
