<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Additive shop upgrade: variant-aware cart identity, unpaid stock reservations,
 * review moderation/verified purchase flags, wishlist, product views/gallery,
 * featured flag and the indexes those screens query.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->cartItems();
        $this->orders();
        $this->productReviews();
        $this->products();
        $this->productImages();
        $this->wishlistItems();
        $this->productViews();
        $this->catalogIndexes();
    }

    public function down(): void
    {
        Schema::dropIfExists('product_views');
        Schema::dropIfExists('wishlist_items');
        Schema::dropIfExists('product_images');

        if (Schema::hasColumn('products', 'is_featured')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->dropIndex('products_featured_index');
                $table->dropColumn('is_featured');
            });
        }

        if (Schema::hasColumn('product_reviews', 'status')) {
            Schema::table('product_reviews', function (Blueprint $table): void {
                $table->dropIndex('product_reviews_product_status_index');
                $table->dropConstrainedForeignId('moderated_by');
                $table->dropColumn(['status', 'verified_purchase', 'moderated_at']);
            });
        }

        if (Schema::hasColumn('orders', 'payment_due_at')) {
            Schema::table('orders', function (Blueprint $table): void {
                $table->dropIndex('orders_unpaid_due_index');
                $table->dropColumn(['payment_due_at', 'stock_reserved_at', 'stock_released_at']);
            });
        }

        if (Schema::hasColumn('cart_items', 'variant_key')) {
            Schema::table('cart_items', function (Blueprint $table): void {
                $table->dropUnique('cart_items_user_product_variant_unique');
                $table->dropColumn('variant_key');
                $table->index(
                    ['user_id', 'product_id', 'product_variant_id'],
                    'cart_items_user_product_variant_index',
                );
            });
        }
    }

    private function cartItems(): void
    {
        if (Schema::hasColumn('cart_items', 'variant_key')) {
            return;
        }

        Schema::table('cart_items', function (Blueprint $table): void {
            $table->string('variant_key', 32)->default('')->after('product_variant_id');
        });

        // Existing rows predate variants, but backfill defensively in case a
        // deployment already wrote product_variant_id manually.
        DB::table('cart_items')->update([
            'variant_key' => DB::raw("COALESCE(CAST(product_variant_id AS CHAR), '')"),
        ]);

        $indexes = collect(Schema::getIndexes('cart_items'))->pluck('name')->all();

        if (in_array('cart_items_user_product_variant_index', $indexes, true)) {
            Schema::table('cart_items', function (Blueprint $table): void {
                $table->dropIndex('cart_items_user_product_variant_index');
            });
        }

        Schema::table('cart_items', function (Blueprint $table): void {
            $table->unique(
                ['user_id', 'product_id', 'variant_key'],
                'cart_items_user_product_variant_unique',
            );
        });
    }

    private function orders(): void
    {
        if (Schema::hasColumn('orders', 'payment_due_at')) {
            return;
        }

        Schema::table('orders', function (Blueprint $table): void {
            $table->timestamp('payment_due_at')->nullable()->after('placed_at');
            $table->timestamp('stock_reserved_at')->nullable()->after('payment_due_at');
            $table->timestamp('stock_released_at')->nullable()->after('stock_reserved_at');

            $table->index(
                ['status', 'payment_status', 'payment_due_at'],
                'orders_unpaid_due_index',
            );
        });
    }

    private function productReviews(): void
    {
        if (Schema::hasColumn('product_reviews', 'status')) {
            return;
        }

        Schema::table('product_reviews', function (Blueprint $table): void {
            $table->string('status', 20)->default('approved')->after('comment');
            $table->boolean('verified_purchase')->default(false)->after('status');
            $table->timestamp('moderated_at')->nullable()->after('verified_purchase');
            $table->foreignId('moderated_by')->nullable()->after('moderated_at')
                ->constrained('users')->nullOnDelete();

            $table->index(['product_id', 'status', 'id'], 'product_reviews_product_status_index');
        });
    }

    private function products(): void
    {
        if (! Schema::hasColumn('products', 'is_featured')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->boolean('is_featured')->default(false)->after('is_active');
                $table->index(['is_featured', 'is_active'], 'products_featured_index');
            });
        }
    }

    private function productImages(): void
    {
        if (Schema::hasTable('product_images')) {
            return;
        }

        Schema::create('product_images', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('url', 500);
            $table->string('alt', 200)->nullable();
            $table->integer('position')->default(0);
            $table->timestamps();

            $table->index(['product_id', 'position']);
        });
    }

    private function wishlistItems(): void
    {
        if (Schema::hasTable('wishlist_items')) {
            return;
        }

        Schema::create('wishlist_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_variant_id')->nullable()
                ->constrained('product_variants')->nullOnDelete();
            $table->string('variant_key', 32)->default('');
            $table->timestamps();

            $table->unique(['user_id', 'product_id', 'variant_key'], 'wishlist_user_product_variant_unique');
            $table->index(['product_id', 'created_at']);
        });
    }

    private function productViews(): void
    {
        if (Schema::hasTable('product_views')) {
            return;
        }

        Schema::create('product_views', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->timestamp('viewed_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'product_id'], 'product_views_user_product_unique');
            $table->index(['product_id', 'viewed_at']);
        });
    }

    private function catalogIndexes(): void
    {
        $indexes = collect(Schema::getIndexes('products'))->pluck('name')->all();

        if (! in_array('products_catalog_filter_index', $indexes, true)) {
            Schema::table('products', function (Blueprint $table): void {
                $table->index(
                    ['is_active', 'vendor_id', 'shop_category_id', 'product_type'],
                    'products_catalog_filter_index',
                );
            });
        }

        if (! in_array('products_brand_index', $indexes, true)) {
            Schema::table('products', function (Blueprint $table): void {
                $table->index('brand');
            });
        }
    }
};
