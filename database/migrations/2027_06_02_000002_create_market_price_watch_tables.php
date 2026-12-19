<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a member follows, as opposed to what they have set a tripwire on.
 *
 * `market_price_alerts` answers "wake me if gold moves five percent". A watch list
 * answers "these are the six numbers I look at every morning" — no threshold, no
 * direction, and it survives the price not moving at all. Keeping them in one table
 * would mean an alert row without a threshold, which is exactly the shape that made
 * the old alerts screen unable to show a plain pin.
 *
 * The mute table exists because a pin on eight currencies is eight notifications a
 * day. Members asked to silence a category, or everything, without unpinning it —
 * so "followed" and "notified about" stay separate knobs, and a category row switches
 * back on after the global one is switched off again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('market_price_watch', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('item_id')->constrained('market_price_items')->cascadeOnDelete();
            $table->unsignedInteger('position')->default(0);
            $table->boolean('notify')->default(true);
            $table->unsignedBigInteger('last_notified_quote_id')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'item_id']);
            $table->index(['user_id', 'position']);
        });

        Schema::create('market_price_notify_prefs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('scope', 16);
            $table->string('key', 40)->default('*');
            $table->boolean('enabled')->default(true);
            $table->timestamps();

            $table->unique(['user_id', 'scope', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('market_price_notify_prefs');
        Schema::dropIfExists('market_price_watch');
    }
};
