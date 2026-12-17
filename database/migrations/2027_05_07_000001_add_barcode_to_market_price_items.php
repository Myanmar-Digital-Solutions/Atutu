<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A retail barcode is the one way to name a product without naming it, so the item
 * master carries it and a scanned EAN answers with a price directly, with no AI call
 * in the path.
 *
 * The column holds the canonical form: the GTIN-14 digits, left-padded with zeros.
 * That is what makes an UPC-A (12) and its EAN-13 (13) twin — the same product, two
 * printed codes — land on one row instead of two, and it is comparable with a plain
 * indexed equality test rather than a function the planner cannot use.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('market_price_items') || Schema::hasColumn('market_price_items', 'barcode')) {
            return;
        }

        Schema::table('market_price_items', function (Blueprint $table): void {
            $table->string('barcode', 14)->nullable()->after('image_url');

            // Unmatched NULLs are the point: most catalogue items are loose produce,
            // sold by weight, that has never had a code printed on it.
            $table->unique('barcode');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('market_price_items', 'barcode')) {
            return;
        }

        Schema::table('market_price_items', function (Blueprint $table): void {
            $table->dropUnique('market_price_items_barcode_unique');
            $table->dropColumn('barcode');
        });
    }
};
