<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Market Prices meta endpoint reads the newest approved quote date on every
 * load. The existing quote indexes all lead with item_id, so that max() scanned
 * the whole table (~64 ms on 11k rows). Leading with status lets the optimizer
 * read one index entry instead.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('market_price_quotes', function (Blueprint $table) {
            $table->index(['status', 'recorded_on'], 'market_price_quotes_status_recorded_on_index');
        });
    }

    public function down(): void
    {
        Schema::table('market_price_quotes', function (Blueprint $table) {
            $table->dropIndex('market_price_quotes_status_recorded_on_index');
        });
    }
};
