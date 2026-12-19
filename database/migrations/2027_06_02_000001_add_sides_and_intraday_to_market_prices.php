<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Two things the price board could not say before this.
 *
 * A dealer quotes a *pair* — what he pays and what he sells for — and the gap
 * between them is the whole reason someone opens the app. One `price` column made
 * every gold and every exchange-rate row a single number, so the board showed an
 * average of two sides that members read as different facts.
 *
 * The second is *when*. `recorded_on` is a DATE, which forces "the change since the
 * previous update" to mean "since yesterday", while the sources this platform copies
 * re-quote through the day. `recorded_at` carries the instant a reading was taken so
 * the move shown is the move since the last reading, and the app can say half past
 * eleven rather than Tuesday.
 *
 * Both new columns are nullable. Everyday goods — bananas, bus fares, a bowl of
 * mohinga — genuinely have one price, and their seeded history has no instant; the
 * reader falls back to the day when the timestamp is absent, so nothing written
 * before this migration changes meaning.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('market_price_quotes', function (Blueprint $table): void {
            $table->unsignedBigInteger('sell_price')->nullable();
            $table->timestamp('recorded_at')->nullable();
        });

        Schema::table('market_price_quotes', function (Blueprint $table): void {
            $table->index(['item_id', 'region', 'recorded_at'], 'market_price_quotes_reading_index');
        });

        Schema::table('market_price_items', function (Blueprint $table): void {
            // Most of the catalogue is priced in kyat. Gold's raw world spot is not,
            // and a rate shown without its currency is a wrong number.
            $table->char('price_currency', 3)->default('MMK');
            // Two-sided items render buy and sell; one-sided items render a price.
            $table->boolean('has_sell_price')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('market_price_quotes', function (Blueprint $table): void {
            $table->dropIndex('market_price_quotes_reading_index');
            $table->dropColumn(['sell_price', 'recorded_at']);
        });

        Schema::table('market_price_items', function (Blueprint $table): void {
            $table->dropColumn(['price_currency', 'has_sell_price']);
        });
    }
};
