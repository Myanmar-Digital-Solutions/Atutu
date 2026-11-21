<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Price items are reference data, but a photo makes a commodity recognisable
 * in the app header. The column holds either an uploaded path served from the
 * image disk or an external URL an admin pasted in.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('market_price_items') || Schema::hasColumn('market_price_items', 'image_url')) {
            return;
        }

        Schema::table('market_price_items', function (Blueprint $table): void {
            $table->string('image_url', 500)->nullable()->after('keywords');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('market_price_items', 'image_url')) {
            return;
        }

        Schema::table('market_price_items', function (Blueprint $table): void {
            $table->dropColumn('image_url');
        });
    }
};
