<?php

namespace Tests\Feature;

use App\Modules\MiniApps\Models\Business;
use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ProductReview;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Shop\Models\VendorShipment;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ShopFulfillmentTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function joinShop(User $user, array $attributes = []): Vendor
    {
        $name = (string) ($attributes['name'] ?? 'Aung Handmade');
        $base = Str::slug($name) ?: 'shop';
        $slug = $base;
        $suffix = 2;

        while (Vendor::query()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$suffix++;
        }

        return Vendor::query()->create(array_merge([
            'user_id' => $user->id,
            'name' => $name,
            'slug' => $slug,
            'phone' => '09123456789',
            'viber' => '09123456789',
            'facebook' => 'https://facebook.com/'.$slug,
            'address' => 'No. 12, Bogyoke Road',
            'city' => 'Yangon',
            'nrc_number' => '12/ABC(N)123456',
            'payout_method' => Vendor::PAYOUT_WALLET,
            'status' => Vendor::STATUS_ACTIVE,
            'commission_rate' => 10,
            'seller_policy_accepted_at' => now(),
            'application_submitted_at' => now(),
            'approved_at' => now(),
            'registration_fee' => 30000,
            'registration_paid_at' => now(),
        ], $attributes));
    }

    private function sellerProduct(User $user, array $attributes = []): Product
    {
        Sanctum::actingAs($user);

        $id = (int) $this->postJson('/api/vendor/products', array_merge([
            'name' => 'Lacquer Bowl',
            'price' => 2000,
            'stock_quantity' => 10,
        ], $attributes))
            ->assertCreated()
            ->json('id');

        return Product::query()->findOrFail($id);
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

    private function addToCart(User $user, Product $product, int $quantity = 1): void
    {
        Sanctum::actingAs($user);

        $this->postJson('/api/shop/cart', [
            'product_id' => $product->id,
            'quantity' => $quantity,
        ])->assertOk();
    }

    private function checkout(User $buyer, bool $useWallet = true): Order
    {
        Sanctum::actingAs($buyer);

        $id = (int) $this->postJson('/api/orders', [
            'shipping_address' => [
                'name' => 'Aung Aung',
                'phone' => '09777777777',
                'address' => 'No. 12, Bogyoke Road',
                'city' => 'Yangon',
            ],
            'use_wallet' => $useWallet,
        ])->assertCreated()->json('id');

        return Order::query()->findOrFail($id);
    }

    public function test_shipping_is_charged_once_per_shop(): void
    {
        config(['atutu.shop.shipping_fee' => 500]);

        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $buyer = User::factory()->create();

        $this->joinShop($alice, ['name' => 'Aung Handmade', 'shipping_fee' => 300]);
        $bowl = $this->sellerProduct($alice, ['name' => 'Lacquer Bowl', 'price' => 1000]);

        $this->joinShop($bob, ['name' => 'Bob Bags']);
        $tote = $this->sellerProduct($bob, ['name' => 'Canvas Tote', 'price' => 4000]);

        $this->addToCart($buyer, $bowl);
        $this->addToCart($buyer, $tote);

        Sanctum::actingAs($buyer);
        $this->getJson('/api/shop/cart')
            ->assertOk()
            ->assertJsonPath('shipping_fee', 800)
            ->assertJsonCount(2, 'shipping');

        $this->postJson('/api/shop/checkout/quote')
            ->assertOk()
            ->assertJsonPath('data.shipping_fee', 800)
            ->assertJsonCount(2, 'data.shipping');

        $this->fundWallet($buyer, 6000);
        $order = $this->checkout($buyer);

        $this->assertSame(5800, $order->total);
        $this->assertSame(800, $order->shipping_fee);
        $this->assertCount(2, $order->shipping_details);
        $this->assertSame(VendorShipment::STATUS_PROCESSING, VendorShipment::query()
            ->where('order_id', $order->id)
            ->where('vendor_id', Vendor::query()->where('user_id', $alice->id)->value('id'))
            ->value('status'));

        Sanctum::actingAs($alice);
        $this->getJson('/api/vendor/orders')
            ->assertOk()
            ->assertJsonPath('data.0.vendor_subtotal', 1000)
            ->assertJsonPath('data.0.shipping.shipping_fee', 300)
            ->assertJsonPath('data.0.shipment.status', VendorShipment::STATUS_PROCESSING);
    }

    public function test_vendors_can_offer_free_shipping_over_a_threshold(): void
    {
        config(['atutu.shop.shipping_fee' => 500]);

        $seller = User::factory()->create();
        $buyer = User::factory()->create();

        $this->joinShop($seller, [
            'shipping_fee' => 300,
            'free_shipping_threshold' => 2000,
            'delivery_note' => 'Ships within Yangon in 2 days.',
        ]);
        $product = $this->sellerProduct($seller, ['price' => 1000]);

        $this->addToCart($buyer, $product, 2);

        Sanctum::actingAs($buyer);
        $this->postJson('/api/shop/checkout/quote')
            ->assertOk()
            ->assertJsonPath('data.shipping_fee', 0)
            ->assertJsonPath('data.shipping.0.free_shipping', true)
            ->assertJsonPath('data.shipping.0.free_shipping_threshold', 2000)
            ->assertJsonPath('data.shipping.0.delivery_note', 'Ships within Yangon in 2 days.');

        $this->getJson('/api/shop/vendors/'.$product->vendor->slug)
            ->assertOk()
            ->assertJsonPath('data.effective_shipping_fee', 300)
            ->assertJsonPath('data.free_shipping_threshold', 2000)
            ->assertJsonPath('data.delivery_note', 'Ships within Yangon in 2 days.');
    }

    public function test_platform_delivery_fee_bounds_are_applied(): void
    {
        config([
            'atutu.shop.shipping_fee' => 0,
            'atutu.shop.delivery_fee_min' => 5000,
            'atutu.shop.delivery_fee_max' => 10000,
        ]);

        $seller = User::factory()->create();
        $buyer = User::factory()->create();

        $this->joinShop($seller, ['shipping_fee' => 300, 'free_shipping_threshold' => 5000]);
        $product = $this->sellerProduct($seller, ['price' => 1000]);
        $this->addToCart($buyer, $product);

        Sanctum::actingAs($buyer);
        $this->postJson('/api/shop/checkout/quote')
            ->assertOk()
            ->assertJsonPath('data.shipping_fee', 5000);

        $this->addToCart($buyer, $product, 5);

        $this->postJson('/api/shop/checkout/quote')
            ->assertOk()
            ->assertJsonPath('data.shipping_fee', 0);
    }

    public function test_platform_delivery_fee_cap_applies_to_seller_rates(): void
    {
        config([
            'atutu.shop.shipping_fee' => 0,
            'atutu.shop.delivery_fee_max' => 10000,
        ]);

        $seller = User::factory()->create();
        $buyer = User::factory()->create();

        $this->joinShop($seller, ['shipping_fee' => 25000]);
        $product = $this->sellerProduct($seller, ['price' => 1000]);
        $this->addToCart($buyer, $product);

        Sanctum::actingAs($buyer);
        $this->postJson('/api/shop/checkout/quote')
            ->assertOk()
            ->assertJsonPath('data.shipping_fee', 10000);
    }

    public function test_vendors_progress_only_their_own_shipment(): void
    {
        config(['atutu.shop.shipping_fee' => 0]);

        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $buyer = User::factory()->create();

        $this->joinShop($alice, ['name' => 'Aung Handmade']);
        $bowl = $this->sellerProduct($alice, ['name' => 'Lacquer Bowl', 'price' => 1000]);

        $this->joinShop($bob, ['name' => 'Bob Bags']);
        $tote = $this->sellerProduct($bob, ['name' => 'Canvas Tote', 'price' => 1000]);

        $this->addToCart($buyer, $bowl);
        $this->addToCart($buyer, $tote);

        $this->fundWallet($buyer, 5000);
        $order = $this->checkout($buyer);

        $this->assertSame(2, VendorShipment::query()->where('order_id', $order->id)->count());

        Sanctum::actingAs($alice);
        $this->postJson('/api/vendor/orders/'.$order->id.'/fulfillment', [
            'status' => 'shipped',
            'carrier' => 'KBZ Express',
            'tracking_number' => 'KBZ-123',
        ])
            ->assertOk()
            ->assertJsonPath('data.shipment.status', 'shipped')
            ->assertJsonPath('data.shipment.carrier', 'KBZ Express')
            ->assertJsonPath('data.status', Order::STATUS_PROCESSING);

        // Only the seller that sold the item can progress that shipment.
        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/vendor/orders/'.$order->id.'/fulfillment', [
            'status' => 'shipped',
        ])->assertForbidden();

        Sanctum::actingAs($bob);
        $this->postJson('/api/vendor/orders/'.$order->id.'/fulfillment', [
            'status' => 'shipped',
        ])->assertOk()->assertJsonPath('data.status', Order::STATUS_SHIPPED);

        $this->postJson('/api/vendor/orders/'.$order->id.'/fulfillment', [
            'status' => 'completed',
        ])->assertOk()->assertJsonPath('data.status', Order::STATUS_SHIPPED);

        Sanctum::actingAs($alice);
        $this->postJson('/api/vendor/orders/'.$order->id.'/fulfillment', [
            'status' => 'completed',
        ])->assertOk();

        $order->refresh();
        $this->assertSame(Order::STATUS_COMPLETED, $order->status);
        $this->assertSame(
            [Order::STATUS_SHIPPED, Order::STATUS_COMPLETED],
            $order->events()
                ->whereIn('status', [Order::STATUS_SHIPPED, Order::STATUS_COMPLETED])
                ->orderBy('id')
                ->pluck('status')
                ->unique()
                ->values()
                ->all(),
        );

        // Completed is terminal.
        $this->postJson('/api/vendor/orders/'.$order->id.'/fulfillment', [
            'status' => 'shipped',
        ])->assertStatus(422);

        $this->assertGreaterThanOrEqual(4, UserNotification::query()
            ->where('user_id', $buyer->id)
            ->where('type', 'order.fulfillment')
            ->count());
    }

    public function test_unpaid_orders_cannot_be_fulfilled(): void
    {
        $seller = User::factory()->create();
        $buyer = User::factory()->create();

        $this->joinShop($seller);
        $product = $this->sellerProduct($seller, ['price' => 1000]);

        $this->addToCart($buyer, $product);
        $order = $this->checkout($buyer, false);

        Sanctum::actingAs($seller);
        $this->postJson('/api/vendor/orders/'.$order->id.'/fulfillment', [
            'status' => 'shipped',
            'carrier' => 'KBZ Express',
        ])->assertStatus(422)->assertJsonValidationErrors('status');
    }

    public function test_public_shop_profile_includes_business_hours_and_review_rating(): void
    {
        $seller = User::factory()->create();
        $reviewer = User::factory()->create();

        $shop = $this->joinShop($seller, [
            'name' => 'Aung Handmade',
            'shipping_fee' => 250,
        ]);

        $business = Business::query()->create([
            'name' => 'Aung Cafe',
            'slug' => 'aung-cafe',
            'category' => Business::CATEGORY_CAFE,
            'rating' => 4.4,
            'cover_url' => 'https://cdn.example.com/cover.jpg',
            'opening_hours' => [
                'sun' => '00:00-23:59',
                'mon' => '00:00-23:59',
                'tue' => '00:00-23:59',
                'wed' => '00:00-23:59',
                'thu' => '00:00-23:59',
                'fri' => '00:00-23:59',
                'sat' => '00:00-23:59',
            ],
            'is_active' => true,
        ]);

        $shop->businesses()->attach($business->id);

        $first = $this->sellerProduct($seller, ['name' => 'Lacquer Bowl', 'price' => 3000]);
        $second = $this->sellerProduct($seller, ['name' => 'Teak Tray', 'price' => 1000]);
        $third = $this->sellerProduct($seller, ['name' => 'Lacquer Vase', 'price' => 2000]);

        ProductReview::query()->create([
            'product_id' => $first->id,
            'user_id' => $reviewer->id,
            'rating' => 4,
            'comment' => 'Lovely finish.',
        ]);
        ProductReview::query()->create([
            'product_id' => $second->id,
            'user_id' => User::factory()->create()->id,
            'rating' => 5,
            'comment' => 'Quick delivery.',
        ]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/shop/vendors/'.$shop->slug.'?limit=2&page=1&sort=price_asc')
            ->assertOk()
            ->assertJsonCount(2, 'data.products')
            ->assertJsonPath('data.products.0.id', $second->id)
            ->assertJsonPath('data.products_has_more', true)
            ->assertJsonPath('data.products_page', 1)
            ->assertJsonPath('data.rating_average', 4.5)
            ->assertJsonPath('data.rating_count', 2)
            ->assertJsonPath('data.business.name', 'Aung Cafe')
            ->assertJsonPath('data.business.cover_url', 'https://cdn.example.com/cover.jpg')
            ->assertJsonPath('data.business.today_hours', '00:00-23:59')
            ->assertJsonPath('data.business.is_open_now', true)
            ->assertJsonPath('data.effective_shipping_fee', 250);

        $this->getJson('/api/shop/vendors/'.$shop->slug.'?limit=2&page=2&sort=price_asc')
            ->assertOk()
            ->assertJsonCount(1, 'data.products')
            ->assertJsonPath('data.products.0.id', $first->id)
            ->assertJsonPath('data.products_has_more', false);

        $this->getJson('/api/shop/vendors/'.$shop->slug.'?q=Vase')
            ->assertOk()
            ->assertJsonCount(1, 'data.products')
            ->assertJsonPath('data.products.0.id', $third->id);
    }

    public function test_admin_status_changes_are_mirrored_on_shipments(): void
    {
        config(['atutu.shop.shipping_fee' => 0]);

        $seller = User::factory()->create();
        $buyer = User::factory()->create();

        $this->joinShop($seller);
        $product = $this->sellerProduct($seller, ['price' => 1000]);

        $this->addToCart($buyer, $product);
        $this->fundWallet($buyer, 5000);
        $order = $this->checkout($buyer);

        $this->actingAs(User::factory()->admin()->create());
        $this->post(route('admin.shop.orders.status', $order), ['status' => Order::STATUS_SHIPPED])
            ->assertRedirect();

        $this->assertSame(VendorShipment::STATUS_SHIPPED, VendorShipment::query()
            ->where('order_id', $order->id)
            ->value('status'));

        $this->post(route('admin.shop.orders.status', $order), ['status' => Order::STATUS_COMPLETED])
            ->assertRedirect();

        $this->assertSame(VendorShipment::STATUS_COMPLETED, VendorShipment::query()
            ->where('order_id', $order->id)
            ->value('status'));
    }
}
