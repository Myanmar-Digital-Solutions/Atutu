<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trade_listings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('title', 180);
            $table->string('slug', 200)->unique();
            $table->string('trade_type', 20)->default('marketplace');
            $table->string('intent', 20)->default('offer');
            $table->string('category', 40)->default('other');
            $table->text('description')->nullable();
            $table->unsignedBigInteger('quantity')->nullable();
            $table->string('unit', 30)->nullable();
            $table->unsignedBigInteger('price')->nullable();
            $table->string('currency', 3)->default('MMK');
            $table->unsignedBigInteger('min_order')->nullable();
            $table->string('location', 120)->nullable();
            $table->string('contact_phone', 40)->nullable();
            $table->string('contact_email', 160)->nullable();
            $table->string('image_url', 500)->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->string('status', 20)->default('active');
            $table->boolean('is_featured')->default(false);
            $table->unsignedInteger('views_count')->default(0);
            $table->timestamps();

            $table->index(['status', 'trade_type']);
            $table->index(['status', 'category']);
            $table->index(['status', 'is_featured']);
            $table->index(['user_id', 'created_at']);
        });

        Schema::create('trade_inquiries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trade_listing_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->text('message');
            $table->unsignedBigInteger('quantity')->nullable();
            $table->unsignedBigInteger('offered_price')->nullable();
            $table->string('status', 20)->default('pending');
            $table->timestamps();

            $table->unique(['trade_listing_id', 'user_id']);
            $table->index(['user_id', 'created_at']);
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trade_inquiries');
        Schema::dropIfExists('trade_listings');
    }
};
