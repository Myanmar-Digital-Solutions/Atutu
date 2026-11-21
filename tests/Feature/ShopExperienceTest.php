<?php

namespace Tests\Feature;

use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ProductReview;
use App\Modules\Shop\Models\ProductVariant;
use App\Modules\Shop\Models\ShopCategory;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ShopExperienceTest extends TestCase
{
    use RefreshDatabase;

    private function product(array $attributes = []): Product
    {
        return Product::query()->create(array_merge([
            'name' => 'Classic Tote',
            'slug' => 'classic-tote-'.uniqid(),
            'sku' => 'SKU-'.uniqid(),
            'price' => 2000,
            'currency' => 'ATT',
            'stock_quantity' => 5,
            'is_active' => true,
        ], $attributes));
    }

    private function variant(Product $product, array $attributes = []): ProductVariant
    {
        return ProductVariant::query()->create(array_merge([
            'product_id' => $product->id,
            'name' => 'Default',
            'price' => 2000,
            'stock_quantity' => 5,
            'is_active' => true,
            'position' => 0,
        ], $attributes));
    }

    private function paymentMethod(User $user): int
    {
        Sanctum::actingAs($user);

        return (int) $this->postJson('/api/payment-methods', [
            'type' => 'card',
            'card_number' => '4242424242424242',
            'exp_month' => 12,
            'exp_year' => now()->year + 2,
            'cvv' => '123',
        ])->assertCreated()->json('id');
    }

    private function fundWallet(User $user, int $amount): void
    {
        $method = $this->paymentMethod($user);

        $this->postJson('/api/wallet/topups', [
            'amount' => $amount,
            'payment_method_id' => $method,
        ])->assertCreated();
    }

    /**
     * @return array<string, mixed>
     */
    private function shipping(): array
    {
        return [
            'name' => 'Aung Aung',
            'phone' => '09777777777',
            'address' => 'No. 12, Bogyoke Road',
            'city' => 'Yangon',
        ];
    }

    public function test_variant_products_require_an_option_and_preserve_it_through_checkout(): void
    {
        $user = User::factory()->create();
        $product = $this->product(['stock_quantity' => 0]);
        $small = $this->variant($product, ['name' => 'Small', 'price' => 1500, 'stock_quantity' => 2]);

        $this->fundWallet($user, 10000);
        Sanctum::actingAs($user);

        $this->postJson('/api/shop/cart', ['product_id' => $product->id, 'quantity' => 1])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('product_variant_id');

        $this->postJson('/api/shop/cart', [
            'product_id' => $product->id,
            'product_variant_id' => $small->id,
            'quantity' => 1,
        ])->assertOk()
            ->assertJsonPath('subtotal', 1500)
            ->assertJsonPath('items.0.product_variant_id', $small->id)
            ->assertJsonPath('items.0.variant.name', 'Small');

        $order = $this->postJson('/api/orders', [
            'shipping_address' => $this->shipping(),
            'use_wallet' => true,
        ])->assertCreated()
            ->assertJsonPath('total', 1500)
            ->assertJsonPath('items.0.product_variant_id', $small->id)
            ->assertJsonPath('items.0.variant_name', 'Small')
            ->json();

        $this->assertSame(1, $small->refresh()->stock_quantity);
        $this->assertSame(0, $product->refresh()->stock_quantity);

        $this->postJson('/api/orders/'.$order['id'].'/cancel')->assertOk();

        $this->assertSame(2, $small->refresh()->stock_quantity);
        $this->assertSame(0, $product->refresh()->stock_quantity);
    }

    public function test_product_resource_exposes_variants_and_gallery_images(): void
    {
        $product = $this->product();
        $this->variant($product, ['name' => 'Red']);
        $product->images()->create(['url' => 'https://example.test/a.jpg', 'position' => 0]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/shop/products/'.$product->id)
            ->assertOk()
            ->assertJsonPath('requires_variant', true)
            ->assertJsonPath('variants.0.name', 'Red')
            ->assertJsonPath('images.0.url', 'https://example.test/a.jpg')
            ->assertJsonPath('effective_price', 2000);
    }

    public function test_wishlist_items_can_be_added_listed_and_removed(): void
    {
        $user = User::factory()->create();
        $product = $this->product();
        $variant = $this->variant($product, ['name' => 'Large']);

        Sanctum::actingAs($user);

        $this->getJson('/api/shop/wishlist')->assertOk()->assertJsonCount(0, 'data');

        $this->postJson('/api/shop/wishlist', [
            'product_id' => $product->id,
            'product_variant_id' => $variant->id,
        ])->assertCreated()
            ->assertJsonPath('product_id', $product->id)
            ->assertJsonPath('variant.name', 'Large');

        $this->getJson('/api/shop/wishlist')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.product.id', $product->id);

        $this->deleteJson('/api/shop/wishlist/'.$product->id.'?variant='.$variant->id)
            ->assertNoContent();

        $this->getJson('/api/shop/wishlist')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_shop_home_returns_featured_sale_and_category_sections(): void
    {
        $category = ShopCategory::query()->create([
            'name' => 'Bags',
            'slug' => 'bags',
            'position' => 0,
            'is_active' => true,
        ]);

        $featured = $this->product([
            'name' => 'Featured Bag',
            'shop_category_id' => $category->id,
            'is_featured' => true,
        ]);
        $sale = $this->product([
            'name' => 'Sale Bag',
            'price' => 5000,
            'sale_price' => 4000,
            'shop_category_id' => $category->id,
        ]);

        Sanctum::actingAs(User::factory()->create());

        $response = $this->getJson('/api/shop/home')->assertOk();
        $featuredIds = array_column($response->json('featured'), 'id');
        $saleIds = array_column($response->json('on_sale'), 'id');

        $this->assertContains($featured->id, $featuredIds);
        $this->assertContains($sale->id, $saleIds);
        $this->assertSame('bags', $response->json('categories.0.slug'));
    }

    public function test_catalog_filters_by_price_brand_condition_and_rating(): void
    {
        $cheap = $this->product([
            'name' => 'Cheap Used Bag',
            'price' => 1000,
            'brand' => 'Acme',
            'condition' => Product::CONDITION_USED,
        ]);
        $premium = $this->product([
            'name' => 'Premium New Bag',
            'price' => 9000,
            'brand' => 'Lux',
            'condition' => Product::CONDITION_NEW,
        ]);

        ProductReview::query()->create([
            'product_id' => $premium->id,
            'user_id' => User::factory()->create()->id,
            'rating' => 5,
            'status' => ProductReview::STATUS_APPROVED,
            'verified_purchase' => true,
        ]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/shop/products?price_max=2000')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $cheap->id);

        $this->getJson('/api/shop/products?brand=Lux')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $premium->id);

        $this->getJson('/api/shop/products?condition=used')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $cheap->id);

        $this->getJson('/api/shop/products?rating_min=4')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $premium->id);
    }

    public function test_unpaid_orders_release_reserved_stock_after_the_payment_window(): void
    {
        $user = User::factory()->create();
        $product = $this->product(['stock_quantity' => 5]);

        $this->paymentMethod($user);
        $methodId = (int) \App\Modules\Payments\Models\PaymentMethod::query()
            ->where('user_id', $user->id)
            ->value('id');
        Sanctum::actingAs($user);

        $this->postJson('/api/shop/cart', ['product_id' => $product->id, 'quantity' => 2])->assertOk();

        $orderId = $this->postJson('/api/orders', ['shipping_address' => $this->shipping()])
            ->assertCreated()
            ->assertJsonPath('payment_status', Order::PAYMENT_UNPAID)
            ->json('id');

        $this->assertSame(3, $product->refresh()->stock_quantity);

        Order::query()->whereKey($orderId)->update(['payment_due_at' => now()->subMinute()]);

        $this->artisan('shop:release-abandoned-orders')->assertSuccessful();

        $order = Order::query()->findOrFail($orderId);

        $this->assertSame(Order::STATUS_CANCELLED, $order->status);
        $this->assertNotNull($order->stock_released_at);
        $this->assertSame(5, $product->refresh()->stock_quantity);

        $this->postJson('/api/orders/'.$orderId.'/pay', [
            'payment_method_id' => $methodId,
        ])->assertUnprocessable();
    }
}
