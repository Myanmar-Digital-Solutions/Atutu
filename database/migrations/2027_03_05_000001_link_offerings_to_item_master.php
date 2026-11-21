<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * market_price_items is the platform-wide item master: a commodity is entered
 * once and shop products (including restaurant dishes) and B2B trade products
 * reference it, so the same "rice" or "diesel" is not retyped per module.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('products') && ! Schema::hasColumn('products', 'item_id')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->foreignId('item_id')->nullable()->after('shop_category_id')
                    ->constrained('market_price_items')->nullOnDelete();
                $table->index('item_id');
            });
        }

        if (Schema::hasTable('trade_products') && ! Schema::hasColumn('trade_products', 'item_id')) {
            Schema::table('trade_products', function (Blueprint $table): void {
                $table->foreignId('item_id')->nullable()->after('shop_product_id')
                    ->constrained('market_price_items')->nullOnDelete();
                $table->index('item_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('products', 'item_id')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('item_id');
            });
        }

        if (Schema::hasColumn('trade_products', 'item_id')) {
            Schema::table('trade_products', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('item_id');
            });
        }
    }
};
