<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Foodpanda-style restaurant discovery and menu options: cuisine tags and a
 * delivery estimate on the vendor, plus dish option groups (size, extras,
 * spice level) that flow through the cart and the order snapshot.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('vendors', 'cuisines')) {
            Schema::table('vendors', function (Blueprint $table): void {
                $table->json('cuisines')->nullable()->after('delivery_note');
                $table->unsignedSmallInteger('delivery_minutes')->nullable()->after('cuisines');
                $table->boolean('is_featured')->default(false)->after('delivery_minutes');

                $table->index(['is_featured', 'status'], 'vendors_featured_status_idx');
            });
        }

        if (! Schema::hasTable('product_option_groups')) {
            Schema::create('product_option_groups', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('product_id')->constrained()->cascadeOnDelete();
                $table->string('name', 120);
                $table->string('description', 255)->nullable();
                $table->unsignedTinyInteger('min_select')->default(0);
                $table->unsignedTinyInteger('max_select')->default(1);
                $table->boolean('is_required')->default(false);
                $table->unsignedSmallInteger('position')->default(0);
                $table->timestamps();

                $table->index(['product_id', 'position']);
            });
        }

        if (! Schema::hasTable('product_options')) {
            Schema::create('product_options', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('product_option_group_id')->constrained()->cascadeOnDelete();
                $table->string('name', 120);
                $table->bigInteger('price_delta')->default(0);
                $table->boolean('is_default')->default(false);
                $table->boolean('is_active')->default(true);
                $table->unsignedSmallInteger('position')->default(0);
                $table->timestamps();

                $table->index(['product_option_group_id', 'position']);
                $table->index(['product_option_group_id', 'is_active']);
            });
        }

        if (! Schema::hasColumn('cart_items', 'options')) {
            Schema::table('cart_items', function (Blueprint $table): void {
                $table->json('options')->nullable()->after('variant_key');
            });
        }

        if (! Schema::hasColumn('order_items', 'options')) {
            Schema::table('order_items', function (Blueprint $table): void {
                $table->json('options')->nullable()->after('variant_name');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('order_items', 'options')) {
            Schema::table('order_items', function (Blueprint $table): void {
                $table->dropColumn('options');
            });
        }

        if (Schema::hasColumn('cart_items', 'options')) {
            Schema::table('cart_items', function (Blueprint $table): void {
                $table->dropColumn('options');
            });
        }

        Schema::dropIfExists('product_options');
        Schema::dropIfExists('product_option_groups');

        if (Schema::hasColumn('vendors', 'cuisines')) {
            Schema::table('vendors', function (Blueprint $table): void {
                $table->dropIndex('vendors_featured_status_idx');
                $table->dropColumn(['cuisines', 'delivery_minutes', 'is_featured']);
            });
        }
    }
};
