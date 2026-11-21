<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('products', 'variant_options')) {
            Schema::table('products', function (Blueprint $table) {
                $table->json('variant_options')->nullable()->after('tags');
            });
        }

        if (! Schema::hasTable('product_variants')) {
            Schema::create('product_variants', function (Blueprint $table) {
                $table->id();
                $table->foreignId('product_id')->constrained()->cascadeOnDelete();
                $table->string('name', 160);
                $table->json('options')->nullable();
                $table->string('sku', 80)->nullable();
                $table->bigInteger('price')->nullable();
                $table->bigInteger('sale_price')->nullable();
                $table->timestamp('sale_ends_at')->nullable();
                $table->integer('stock_quantity')->default(0);
                $table->string('image_url', 500)->nullable();
                $table->boolean('is_active')->default(true);
                $table->integer('position')->default(0);
                $table->timestamps();

                $table->index(['product_id', 'is_active']);
                $table->index('sku');
            });
        }

        if (! Schema::hasColumn('cart_items', 'product_variant_id')) {
            Schema::table('cart_items', function (Blueprint $table) {
                $table->index('user_id');
                $table->index('product_id');
            });

            Schema::table('cart_items', function (Blueprint $table) {
                $table->dropUnique(['user_id', 'product_id']);
                $table->foreignId('product_variant_id')->nullable()->after('product_id')
                    ->constrained('product_variants')->cascadeOnDelete();
                $table->index(
                    ['user_id', 'product_id', 'product_variant_id'],
                    'cart_items_user_product_variant_index',
                );
            });
        }

        if (! Schema::hasTable('vendor_orders')) {
            Schema::create('vendor_orders', function (Blueprint $table) {
                $table->id();
                $table->foreignId('order_id')->constrained()->cascadeOnDelete();
                $table->foreignId('vendor_id')->nullable()->constrained()->nullOnDelete();
                $table->string('number', 50)->unique();
                $table->string('status', 20)->default('pending');
                $table->string('payment_status', 20)->default('unpaid');
                $table->string('payout_status', 20)->default('pending');
                $table->bigInteger('subtotal')->default(0);
                $table->bigInteger('discount_total')->default(0);
                $table->bigInteger('seller_discount')->default(0);
                $table->bigInteger('platform_discount')->default(0);
                $table->bigInteger('shipping_fee')->default(0);
                $table->bigInteger('total')->default(0);
                $table->bigInteger('commission_total')->default(0);
                $table->bigInteger('vendor_total')->default(0);
                $table->string('currency', 3)->default('MMK');
                $table->json('shipping')->nullable();
                $table->timestamp('payout_release_at')->nullable();
                $table->timestamp('payout_released_at')->nullable();
                $table->timestamp('delivered_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->timestamp('cancelled_at')->nullable();
                $table->timestamp('refunded_at')->nullable();
                $table->timestamps();

                $table->unique(['order_id', 'vendor_id']);
                $table->index(['vendor_id', 'status']);
                $table->index(['payout_status', 'payout_release_at']);
                $table->index(['created_at', 'status']);
            });
        }

        if (! Schema::hasColumn('orders', 'shop_coupon_discount')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->bigInteger('shop_coupon_discount')->default(0)->after('coupon_discount');
                $table->json('shop_coupons')->nullable()->after('discount_details');
            });
        }

        if (! Schema::hasColumn('order_items', 'vendor_order_id')) {
            Schema::table('order_items', function (Blueprint $table) {
                $table->foreignId('vendor_order_id')->nullable()->after('order_id')
                    ->constrained('vendor_orders')->nullOnDelete();
                $table->foreignId('product_variant_id')->nullable()->after('product_id')
                    ->constrained('product_variants')->nullOnDelete();
                $table->string('variant_name', 160)->nullable()->after('name');
                $table->bigInteger('seller_discount')->default(0)->after('line_total');
                $table->bigInteger('platform_discount')->default(0)->after('seller_discount');

                $table->index(['vendor_order_id', 'id']);
            });
        }

        if (! Schema::hasColumn('order_events', 'vendor_order_id')) {
            Schema::table('order_events', function (Blueprint $table) {
                $table->foreignId('vendor_order_id')->nullable()->after('order_id')
                    ->constrained('vendor_orders')->cascadeOnDelete();

                $table->index(['vendor_order_id', 'id']);
            });
        }

        if (! Schema::hasColumn('vendor_shipments', 'vendor_order_id')) {
            Schema::table('vendor_shipments', function (Blueprint $table) {
                $table->foreignId('vendor_order_id')->nullable()->after('vendor_id')
                    ->constrained('vendor_orders')->nullOnDelete();

                $table->index('vendor_order_id');
            });
        }

        if (! Schema::hasColumn('coupons', 'issuer')) {
            Schema::table('coupons', function (Blueprint $table) {
                $table->string('issuer', 20)->default('platform')->after('description');
                $table->foreignId('created_by')->nullable()->after('issuer')
                    ->constrained('users')->nullOnDelete();

                $table->index(['issuer', 'vendor_id', 'is_active']);
            });
        }

        if (! Schema::hasTable('shop_follows')) {
            Schema::create('shop_follows', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->foreignId('vendor_id')->constrained()->cascadeOnDelete();
                $table->timestamps();

                $table->unique(['user_id', 'vendor_id']);
                $table->index('vendor_id');
            });
        }

        if (! Schema::hasTable('shop_return_requests')) {
            Schema::create('shop_return_requests', function (Blueprint $table) {
                $table->id();
                $table->string('number', 40)->unique();
                $table->foreignId('order_id')->constrained()->cascadeOnDelete();
                $table->foreignId('vendor_order_id')->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->foreignId('vendor_id')->nullable()->constrained()->nullOnDelete();
                $table->string('status', 20)->default('requested');
                $table->string('reason', 40);
                $table->string('description', 1000)->nullable();
                $table->json('evidence')->nullable();
                $table->bigInteger('refund_amount')->default(0);
                $table->string('refund_status', 20)->default('pending');
                $table->string('tracking_number', 120)->nullable();
                $table->string('vendor_note', 500)->nullable();
                $table->string('admin_note', 500)->nullable();
                $table->timestamp('requested_at')->nullable();
                $table->timestamp('approved_at')->nullable();
                $table->timestamp('rejected_at')->nullable();
                $table->timestamp('shipped_at')->nullable();
                $table->timestamp('received_at')->nullable();
                $table->timestamp('refunded_at')->nullable();
                $table->timestamp('closed_at')->nullable();
                $table->timestamps();

                $table->index(['user_id', 'status']);
                $table->index(['vendor_id', 'status']);
                $table->index(['vendor_order_id', 'status']);
            });
        }

        if (! Schema::hasTable('shop_return_events')) {
            Schema::create('shop_return_events', function (Blueprint $table) {
                $table->id();
                $table->foreignId('shop_return_request_id')->constrained()->cascadeOnDelete();
                $table->string('status', 40);
                $table->string('note', 500)->nullable();
                $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('created_at')->nullable();

                $table->index(['shop_return_request_id', 'id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_return_events');
        Schema::dropIfExists('shop_return_requests');

        Schema::dropIfExists('shop_follows');

        Schema::table('coupons', function (Blueprint $table) {
            $table->dropIndex(['issuer', 'vendor_id', 'is_active']);
            $table->dropConstrainedForeignId('created_by');
            $table->dropColumn('issuer');
        });

        Schema::table('vendor_shipments', function (Blueprint $table) {
            $table->dropIndex(['vendor_order_id']);
            $table->dropConstrainedForeignId('vendor_order_id');
        });

        Schema::table('order_events', function (Blueprint $table) {
            $table->dropIndex(['vendor_order_id', 'id']);
            $table->dropConstrainedForeignId('vendor_order_id');
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->dropIndex(['vendor_order_id', 'id']);
            $table->dropConstrainedForeignId('vendor_order_id');
            $table->dropConstrainedForeignId('product_variant_id');
            $table->dropColumn(['variant_name', 'seller_discount', 'platform_discount']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['shop_coupon_discount', 'shop_coupons']);
        });

        Schema::dropIfExists('vendor_orders');

        Schema::table('cart_items', function (Blueprint $table) {
            $table->dropIndex('cart_items_user_product_variant_index');
            $table->dropConstrainedForeignId('product_variant_id');
            $table->unique(['user_id', 'product_id']);
        });

        Schema::dropIfExists('product_variants');

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('variant_options');
        });
    }
};
