<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketplace_listings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('title', 180);
            $table->string('slug', 220)->unique();
            $table->text('description')->nullable();
            $table->string('listing_type', 20)->default('sell');
            $table->string('category', 40)->default('other');
            $table->string('condition', 20)->nullable();
            $table->string('price_type', 20)->default('negotiable');
            $table->unsignedBigInteger('price')->nullable();
            $table->string('currency', 3)->default('MMK');
            $table->string('brand', 80)->nullable();
            $table->string('model', 80)->nullable();
            $table->unsignedInteger('quantity')->default(1);
            $table->string('location', 120)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->string('contact_phone', 40)->nullable();
            $table->string('contact_email', 160)->nullable();
            $table->json('delivery_options')->nullable();
            $table->string('status', 20)->default('active');
            $table->boolean('is_featured')->default(false);
            $table->unsignedInteger('views_count')->default(0);
            $table->unsignedInteger('favorites_count')->default(0);
            $table->unsignedInteger('offers_count')->default(0);
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('sold_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'category']);
            $table->index(['status', 'listing_type']);
            $table->index(['status', 'condition']);
            $table->index(['status', 'is_featured']);
            $table->index(['user_id', 'status']);
            $table->index(['status', 'price']);
            $table->index(['status', 'expires_at']);
        });

        Schema::create('marketplace_listing_images', function (Blueprint $table) {
            $table->id();
            $table->foreignId('marketplace_listing_id')->constrained()->cascadeOnDelete();
            $table->string('path', 500);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->index(['marketplace_listing_id', 'position']);
        });

        Schema::create('marketplace_favorites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('marketplace_listing_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['marketplace_listing_id', 'user_id']);
            $table->index(['user_id', 'created_at']);
        });

        Schema::create('marketplace_offers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('marketplace_listing_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('amount');
            $table->string('currency', 3)->default('MMK');
            $table->string('message', 500)->nullable();
            $table->string('status', 20)->default('pending');
            $table->timestamps();

            $table->index(['marketplace_listing_id', 'status']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketplace_offers');
        Schema::dropIfExists('marketplace_favorites');
        Schema::dropIfExists('marketplace_listing_images');
        Schema::dropIfExists('marketplace_listings');
    }
};
