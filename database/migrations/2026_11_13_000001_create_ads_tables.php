<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ad_campaigns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('slot', 30)->default('mini_apps');
            $table->string('size', 10)->default('300x30');
            $table->string('headline', 60);
            $table->string('tagline', 100)->nullable();
            $table->string('image_path', 255)->nullable();
            $table->string('link_url', 2048);
            $table->string('target_location', 100)->nullable();
            $table->string('target_audience', 20)->default('everyone');
            $table->unsignedBigInteger('budget');
            $table->unsignedInteger('cpm');
            $table->unsignedBigInteger('spent')->default(0);
            $table->unsignedBigInteger('impressions_count')->default(0);
            $table->unsignedBigInteger('reach_count')->default(0);
            $table->unsignedBigInteger('clicks_count')->default(0);
            $table->string('status', 20)->default('active');
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamps();

            $table->index(['slot', 'status', 'starts_at', 'ends_at']);
            $table->index(['user_id', 'status']);
            $table->index(['status', 'impressions_count']);
        });

        Schema::create('ad_viewers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ad_campaign_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('first_seen_at');
            $table->timestamp('clicked_at')->nullable();
            $table->unique(['ad_campaign_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_viewers');
        Schema::dropIfExists('ad_campaigns');
    }
};
