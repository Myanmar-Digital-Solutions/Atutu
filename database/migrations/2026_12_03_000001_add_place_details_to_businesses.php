<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table): void {
            $table->string('website_url', 500)->nullable()->after('phone');
            $table->json('photos')->nullable()->after('cover_url');
            $table->json('amenities')->nullable()->after('opening_hours');
        });

        Schema::create('business_reviews', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedTinyInteger('rating');
            $table->string('comment', 1000)->nullable();
            $table->timestamps();

            $table->unique(['business_id', 'user_id']);
            $table->index(['business_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_reviews');

        Schema::table('businesses', function (Blueprint $table): void {
            $table->dropColumn(['website_url', 'photos', 'amenities']);
        });
    }
};
