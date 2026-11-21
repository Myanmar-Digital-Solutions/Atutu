<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('market_price_quotes', function (Blueprint $table) {
            $table->foreignId('business_id')
                ->nullable()
                ->after('item_id')
                ->constrained('businesses')
                ->nullOnDelete();

            $table->index(['business_id']);
        });
    }

    public function down(): void
    {
        Schema::table('market_price_quotes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('business_id');
        });
    }
};
