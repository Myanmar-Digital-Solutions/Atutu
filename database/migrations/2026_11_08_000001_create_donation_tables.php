<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('donation_campaigns', function (Blueprint $table) {
            $table->id();
            $table->string('title', 160);
            $table->string('slug', 180)->unique();
            $table->string('organization', 160);
            $table->string('category', 40)->default('community');
            $table->text('description')->nullable();
            $table->string('image_url', 500)->nullable();
            $table->unsignedBigInteger('goal_amount')->default(0);
            $table->string('currency', 3)->default('MMK');
            $table->timestamp('ends_at')->nullable();
            $table->boolean('is_featured')->default(false);
            $table->boolean('is_active')->default(true);
            $table->integer('position')->default(0);
            $table->timestamps();

            $table->index(['is_active', 'position']);
            $table->index(['is_active', 'is_featured']);
            $table->index(['is_active', 'category']);
        });

        Schema::create('donations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('donation_campaign_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('amount');
            $table->string('message', 300)->nullable();
            $table->boolean('anonymous')->default(false);
            $table->string('status', 20)->default('completed');
            $table->timestamps();

            $table->index(['donation_campaign_id', 'created_at']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('donations');
        Schema::dropIfExists('donation_campaigns');
    }
};
