<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('market_price_categories', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 40)->unique();
            $table->string('name', 80);
            $table->string('name_myanmar', 120)->default('');
            $table->string('icon', 40)->default('tag');
            $table->string('color', 16)->default('#b45309');
            $table->unsignedInteger('position')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['is_active', 'position']);
        });

        Schema::create('market_price_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('category_id')->constrained('market_price_categories')->cascadeOnDelete();
            $table->string('slug', 80)->unique();
            $table->string('name', 120);
            $table->string('name_myanmar', 160)->default('');
            $table->string('unit', 40);
            $table->string('unit_myanmar', 60)->default('');
            $table->string('description', 255)->nullable();
            $table->string('keywords', 255)->nullable();
            $table->boolean('is_featured')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();

            $table->index(['category_id', 'is_active']);
            $table->index(['is_active', 'is_featured']);
        });

        Schema::create('market_price_quotes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('item_id')->constrained('market_price_items')->cascadeOnDelete();
            $table->string('region', 40);
            $table->unsignedBigInteger('price');
            $table->string('shop_name', 120)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->string('source', 16)->default('admin');
            $table->string('status', 16)->default('approved');
            $table->unsignedBigInteger('submitted_by')->nullable();
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('rejection_reason', 255)->nullable();
            $table->string('note', 255)->nullable();
            $table->date('recorded_on');
            $table->timestamps();

            $table->foreign('submitted_by')->references('id')->on('users')->nullOnDelete();
            $table->foreign('reviewed_by')->references('id')->on('users')->nullOnDelete();
            $table->index(['item_id', 'region', 'recorded_on', 'source', 'shop_name'], 'market_price_quotes_daily_index');
            $table->index(['item_id', 'region', 'status', 'recorded_on']);
            $table->index(['status', 'created_at']);
            $table->index(['latitude', 'longitude']);
        });

        Schema::create('market_price_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('item_id')->constrained('market_price_items')->cascadeOnDelete();
            $table->string('region', 40)->default('all');
            $table->string('direction', 8)->default('any');
            $table->unsignedTinyInteger('threshold_percent')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_notified_at')->nullable();
            $table->foreignId('last_notified_quote_id')->nullable()
                ->constrained('market_price_quotes')->nullOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'item_id', 'region']);
            $table->index(['item_id', 'region', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('market_price_alerts');
        Schema::dropIfExists('market_price_quotes');
        Schema::dropIfExists('market_price_items');
        Schema::dropIfExists('market_price_categories');
    }
};
