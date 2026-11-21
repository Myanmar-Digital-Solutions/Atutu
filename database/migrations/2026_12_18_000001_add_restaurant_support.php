<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Restaurant ordering on top of the Shop module: restaurant vendors expose a
 * menu of untracked products grouped by their own categories, and orders carry
 * delivery/pickup intent plus a kitchen fulfilment queue.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('vendors', 'vendor_type')) {
            Schema::table('vendors', function (Blueprint $table): void {
                $table->string('vendor_type', 20)->default('shop')->after('status');
                $table->boolean('accepts_orders')->default(true)->after('vendor_type');
                $table->unsignedSmallInteger('preparation_minutes')->default(20)->after('accepts_orders');
                $table->bigInteger('min_order_amount')->default(0)->after('preparation_minutes');
                $table->boolean('pickup_enabled')->default(true)->after('min_order_amount');
                $table->boolean('delivery_enabled')->default(true)->after('pickup_enabled');

                $table->index(['vendor_type', 'status']);
            });
        }

        if (! Schema::hasColumn('shop_categories', 'vendor_id')) {
            Schema::table('shop_categories', function (Blueprint $table): void {
                $table->foreignId('vendor_id')->nullable()->after('id')
                    ->constrained()->nullOnDelete();
                $table->index(['vendor_id', 'position']);
            });
        }

        if (! Schema::hasColumn('products', 'track_stock')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->boolean('track_stock')->default(true)->after('stock_quantity');
                $table->unsignedSmallInteger('preparation_minutes')->nullable()->after('track_stock');
                $table->unsignedInteger('calories')->nullable()->after('preparation_minutes');
                $table->json('dietary_tags')->nullable()->after('calories');

                $table->index(['vendor_id', 'track_stock']);
            });
        }

        if (! Schema::hasColumn('orders', 'fulfillment_type')) {
            Schema::table('orders', function (Blueprint $table): void {
                $table->string('fulfillment_type', 20)->default('delivery')->after('payment_status');
                $table->timestamp('scheduled_for')->nullable()->after('fulfillment_type');
                $table->string('contact_phone', 40)->nullable()->after('scheduled_for');

                $table->index(['fulfillment_type', 'created_at']);
            });
        }

        if (! Schema::hasColumn('vendor_shipments', 'accepted_at')) {
            Schema::table('vendor_shipments', function (Blueprint $table): void {
                $table->timestamp('accepted_at')->nullable()->after('note');
                $table->timestamp('preparing_at')->nullable()->after('accepted_at');
                $table->timestamp('ready_at')->nullable()->after('preparing_at');
                $table->timestamp('rejected_at')->nullable()->after('ready_at');
                $table->string('rejection_reason', 500)->nullable()->after('rejected_at');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('vendor_shipments', 'accepted_at')) {
            Schema::table('vendor_shipments', function (Blueprint $table): void {
                $table->dropColumn(['accepted_at', 'preparing_at', 'ready_at', 'rejected_at', 'rejection_reason']);
            });
        }

        if (Schema::hasColumn('orders', 'fulfillment_type')) {
            Schema::table('orders', function (Blueprint $table): void {
                $table->dropIndex(['fulfillment_type', 'created_at']);
                $table->dropColumn(['fulfillment_type', 'scheduled_for', 'contact_phone']);
            });
        }

        if (Schema::hasColumn('products', 'track_stock')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->dropIndex(['vendor_id', 'track_stock']);
                $table->dropColumn(['track_stock', 'preparation_minutes', 'calories', 'dietary_tags']);
            });
        }

        if (Schema::hasColumn('shop_categories', 'vendor_id')) {
            Schema::table('shop_categories', function (Blueprint $table): void {
                $table->dropIndex(['vendor_id', 'position']);
                $table->dropConstrainedForeignId('vendor_id');
            });
        }

        if (Schema::hasColumn('vendors', 'vendor_type')) {
            Schema::table('vendors', function (Blueprint $table): void {
                $table->dropIndex(['vendor_type', 'status']);
                $table->dropColumn([
                    'vendor_type',
                    'accepts_orders',
                    'preparation_minutes',
                    'min_order_amount',
                    'pickup_enabled',
                    'delivery_enabled',
                ]);
            });
        }
    }
};
