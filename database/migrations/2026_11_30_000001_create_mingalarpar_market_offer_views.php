<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mingalarpar_market_offer_views', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('offer_id')->constrained('mingalarpar_market_offers')->cascadeOnDelete();
            $table->dateTime('viewed_at');
            $table->timestamps();

            $table->unique(['user_id', 'offer_id'], 'mp_market_offer_views_unique');
            $table->index(['user_id', 'viewed_at'], 'mp_market_offer_views_user_idx');
            $table->index('offer_id', 'mp_market_offer_views_offer_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mingalarpar_market_offer_views');
    }
};
