<?php

namespace Tests\Feature;

use App\Modules\MiniApps\Models\Business;
use App\Modules\Shop\Models\Coupon;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Shop\Models\VendorShipment;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RestaurantTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function joinVendor(User $user, array $attributes = []): Vendor
    {
        $name = (string) ($attributes['name'] ?? 'Shwe Kitchen');
        $base = Str::slug($name) ?: 'vendor';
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
            'address' => 'No. 12, Bogyoke Road',
            'city' => 'Yangon',
            'nrc_number' => '12/ABC(N)123456',
            'payout_method' => Vendor::PAYOUT_WALLET,
            'status' => Vendor::STATUS_ACTIVE,
            'vendor_type' => Vendor::TYPE_RESTAURANT,
            'accepts_orders' => true,
            'preparation_minutes' => 15,
            'min_order_amount' => 0,
            'pickup_enabled' => true,
            'delivery_enabled' => true,
            'shipping_fee' => 300,
            'commission_rate' => 10,
            'seller_policy_accepted_at' => now(),
            'application_submitted_at' => now(),
            'approved_at' => now(),
            'registration_fee' => 30000,
            'registration_paid_at' => now(),
        ], $attributes));
    }

    private function restaurantBusiness(Vendor $vendor, array $attributes = []): Business
    {
        $business = Business::query()->create(array_merge([
            'name' => $vendor->name,
            'slug' => 'restaurant-'.$vendor->id,
            'category' => Business::CATEGORY_RESTAURANT,
            'rating' => 4.3,
            'cover_url' => 'https://cdn.example.com/restaurant.jpg',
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
        ], $attributes));

        $vendor->businesses()->attach($business->id);

        return $business;
    }

    private function menuCategory(User $owner, array $attributes = []): int
    {
        Sanctum::actingAs($owner);

        return (int) $this->postJson('/api/vendor/menu-categories', array_merge([
            'name' => 'Mains',
        ], $attributes))
            ->assertCreated()
            ->json('id');
    }

    private function dish(User $owner, array $attributes = []): Product
    {
        Sanctum::actingAs($owner);

        $id = (int) $this->postJson('/api/vendor/products', array_merge([
            'name' => 'Mohinga',
            'price' => 2000,
            'stock_quantity' => 0,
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

    private function addToCart(User $buyer, Product $product, int $quantity = 1, array $extra = []): void
    {
        Sanctum::actingAs($buyer);

        $this->postJson('/api/shop/cart', array_merge([
            'product_id' => $product->id,
            'quantity' => $quantity,
        ], $extra))->assertOk();
    }

    private function checkout(User $buyer, array $payload = []): Order
    {
        Sanctum::actingAs($buyer);

        $id = (int) $this->postJson('/api/orders', array_merge([
            'shipping_address' => [
                'name' => 'Aung Aung',
                'phone' => '09777777777',
                'address' => 'No. 12, Bogyoke Road',
                'city' => 'Yangon',
            ],
            'use_wallet' => true,
        ], $payload))->assertCreated()->json('id');

        return Order::query()->findOrFail($id);
    }

    public function test_restaurant_listing_and_menu_group_dishes_by_vendor_category(): void
    {
        $owner = User::factory()->create();
        $restaurant = $this->joinVendor($owner, ['name' => 'Shwe Kitchen']);
        $business = $this->restaurantBusiness($restaurant);
        $category = $this->menuCategory($owner, ['name' => 'Mains', 'description' => 'Rice and noodles']);
        $dish = $this->dish($owner, [
            'name' => 'Mohinga',
            'shop_category_id' => $category,
            'preparation_minutes' => 10,
            'calories' => 450,
            'dietary_tags' => ['gluten-free'],
        ]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/restaurants')
            ->assertOk()
            ->assertJsonPath('data.0.id', $restaurant->id)
            ->assertJsonPath('data.0.business.id', $business->id)
            ->assertJsonPath('data.0.is_open_now', true)
            ->assertJsonPath('data.0.products_count', 1)
            ->assertJsonPath('data.0.menu_categories_count', 1);

        $this->getJson('/api/restaurants/'.$restaurant->slug)
            ->assertOk()
            ->assertJsonPath('restaurant.id', $restaurant->id)
            ->assertJsonPath('categories.0.name', 'Mains')
            ->assertJsonPath('categories.0.description', 'Rice and noodles')
            ->assertJsonPath('categories.0.items.0.id', $dish->id)
            ->assertJsonPath('categories.0.items.0.calories', 450)
            ->assertJsonPath('categories.0.items.0.track_stock', false)
            ->assertJsonPath('categories.0.items.0.dietary_tags.0', 'gluten-free')
            ->assertJsonCount(0, 'uncategorized');
    }

    public function test_menu_categories_are_restaurant_only_and_owner_scoped(): void
    {
        $owner = User::factory()->create();
        $this->joinVendor($owner, ['name' => 'Shwe Kitchen']);
        $category = $this->menuCategory($owner);

        $rival = User::factory()->create();
        $this->joinVendor($rival, ['name' => 'Rival Kitchen']);

        Sanctum::actingAs($rival);
        $this->patchJson('/api/vendor/menu-categories/'.$category, ['name' => 'Stolen'])->assertNotFound();
        $this->deleteJson('/api/vendor/menu-categories/'.$category)->assertNotFound();

        $shopkeeper = User::factory()->create();
        $this->joinVendor($shopkeeper, ['name' => 'Corner Shop', 'vendor_type' => Vendor::TYPE_SHOP]);

        Sanctum::actingAs($shopkeeper);
        $this->getJson('/api/vendor/menu-categories')
            ->assertStatus(422)
            ->assertJsonValidationErrors('vendor_type');
    }

    public function test_restaurant_dishes_default_to_untracked_stock_and_keep_food_attributes(): void
    {
        $owner = User::factory()->create();
        $this->joinVendor($owner);
        $category = $this->menuCategory($owner, ['name' => 'Drinks']);

        $tea = $this->dish($owner, [
            'name' => 'Milk Tea',
            'price' => 1500,
            'shop_category_id' => $category,
            'calories' => 210,
            'preparation_minutes' => 5,
            'dietary_tags' => ['vegetarian', 'contains-milk'],
        ]);

        $this->assertFalse($tea->track_stock);
        $this->assertSame(210, $tea->calories);
        $this->assertSame(['vegetarian', 'contains-milk'], $tea->dietary_tags);

        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/restaurants/'.$tea->vendor->slug)
            ->assertOk()
            ->assertJsonPath('categories.0.items.0.stock_quantity', null)
            ->assertJsonPath('categories.0.items.0.in_stock', true)
            ->assertJsonPath('categories.0.items.0.track_stock', false);
    }

    public function test_cart_holds_food_from_one_restaurant_and_replace_starts_a_new_order(): void
    {
        $first = User::factory()->create();
        $this->joinVendor($first, ['name' => 'Shwe Kitchen']);
        $firstDish = $this->dish($first, ['name' => 'Mohinga']);

        $second = User::factory()->create();
        $this->joinVendor($second, ['name' => 'Rakhine Kitchen']);
        $secondDish = $this->dish($second, ['name' => 'Mont Lin Mayar']);

        $shopkeeper = User::factory()->create();
        $this->joinVendor($shopkeeper, ['name' => 'Corner Shop', 'vendor_type' => Vendor::TYPE_SHOP]);
        $soap = $this->dish($shopkeeper, ['name' => 'Soap', 'price' => 800, 'stock_quantity' => 5]);

        $buyer = User::factory()->create();
        $this->addToCart($buyer, $firstDish);

        Sanctum::actingAs($buyer);
        $this->postJson('/api/shop/cart', ['product_id' => $secondDish->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('product_id');

        $this->postJson('/api/shop/cart', ['product_id' => $soap->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('product_id');

        $this->postJson('/api/shop/cart', ['product_id' => $soap->id, 'replace' => true])
            ->assertOk()
            ->assertJsonPath('item_count', 1)
            ->assertJsonPath('items.0.product.id', $soap->id)
            ->assertJsonPath('restaurant', null);

        $this->postJson('/api/shop/cart', ['product_id' => $secondDish->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('product_id');

        $this->postJson('/api/shop/cart', ['product_id' => $secondDish->id, 'replace' => true])
            ->assertOk()
            ->assertJsonPath('item_count', 1)
            ->assertJsonPath('items.0.product.id', $secondDish->id)
            ->assertJsonPath('restaurant.id', $secondDish->vendor_id);
    }

    public function test_pickup_checkout_skips_shipping_and_enforces_the_minimum_order(): void
    {
        config(['atutu.shop.shipping_fee' => 500]);

        $owner = User::factory()->create();
        $restaurant = $this->joinVendor($owner, ['name' => 'Shwe Kitchen', 'min_order_amount' => 3000]);
        $dish = $this->dish($owner, ['name' => 'Mohinga', 'price' => 2000]);

        $buyer = User::factory()->create();
        $this->addToCart($buyer, $dish);

        Sanctum::actingAs($buyer);
        $this->postJson('/api/shop/checkout/quote', ['fulfillment_type' => 'pickup'])
            ->assertOk()
            ->assertJsonPath('data.shipping_fee', 0)
            ->assertJsonPath('data.fulfillment_type', 'pickup');

        $this->getJson('/api/shop/cart?fulfillment_type=pickup')
            ->assertOk()
            ->assertJsonPath('shipping_fee', 0)
            ->assertJsonPath('restaurant.meets_min_order', false)
            ->assertJsonPath('restaurant.min_order_amount', 3000);

        $this->postJson('/api/orders', [
            'fulfillment_type' => 'pickup',
            'contact_phone' => '09777777777',
            'use_wallet' => false,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('cart');

        Sanctum::actingAs($buyer);
        $this->postJson('/api/shop/cart', ['product_id' => $dish->id, 'quantity' => 1])->assertOk();

        $this->fundWallet($buyer, 6000);

        $order = $this->checkout($buyer, [
            'fulfillment_type' => 'pickup',
            'contact_phone' => '09777777777',
        ]);

        $this->assertSame(Order::FULFILLMENT_PICKUP, $order->fulfillment_type);
        $this->assertSame(0, $order->shipping_fee);
        $this->assertSame(4000, $order->total);
        $this->assertSame('09777777777', $order->contact_phone);
        $this->assertSame(VendorShipment::STATUS_PENDING, VendorShipment::query()
            ->where('order_id', $order->id)
            ->where('vendor_id', $restaurant->id)
            ->value('status'));
    }

    public function test_kitchen_queue_moves_paid_orders_through_the_restaurant_flow(): void
    {
        config(['atutu.shop.shipping_fee' => 0]);

        $owner = User::factory()->create();
        $restaurant = $this->joinVendor($owner, ['name' => 'Shwe Kitchen']);
        $dish = $this->dish($owner, ['name' => 'Mohinga', 'price' => 2000]);

        $buyer = User::factory()->create();
        $this->addToCart($buyer, $dish);
        $this->fundWallet($buyer, 5000);
        $order = $this->checkout($buyer);

        Sanctum::actingAs($owner);
        $this->getJson('/api/vendor/restaurant/orders')
            ->assertOk()
            ->assertJsonPath('data.0.order_id', $order->id)
            ->assertJsonPath('data.0.status', VendorShipment::STATUS_PENDING)
            ->assertJsonPath('counts.pending', 1)
            ->assertJsonPath('data.0.items.0.name', 'Mohinga');

        $this->postJson('/api/vendor/restaurant/orders/'.$order->id.'/status', ['status' => 'accepted'])
            ->assertOk()
            ->assertJsonPath('data.status', VendorShipment::STATUS_ACCEPTED);

        $this->postJson('/api/vendor/restaurant/orders/'.$order->id.'/status', ['status' => 'preparing'])
            ->assertOk()
            ->assertJsonPath('data.status', VendorShipment::STATUS_PREPARING);

        $this->postJson('/api/vendor/restaurant/orders/'.$order->id.'/status', ['status' => 'ready'])
            ->assertOk()
            ->assertJsonPath('data.status', VendorShipment::STATUS_READY);

        $this->assertSame(Order::STATUS_PROCESSING, $order->refresh()->status);

        $shipment = VendorShipment::query()
            ->where('order_id', $order->id)
            ->where('vendor_id', $restaurant->id)
            ->firstOrFail();
        $this->assertNotNull($shipment->accepted_at);
        $this->assertNotNull($shipment->preparing_at);
        $this->assertNotNull($shipment->ready_at);

        $this->postJson('/api/vendor/restaurant/orders/'.$order->id.'/status', ['status' => 'completed'])
            ->assertOk()
            ->assertJsonPath('data.status', VendorShipment::STATUS_COMPLETED);

        $this->assertSame(Order::STATUS_COMPLETED, $order->refresh()->status);

        $this->postJson('/api/vendor/restaurant/orders/'.$order->id.'/status', ['status' => 'accepted'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');
    }

    public function test_restaurant_rejection_cancels_and_refunds_the_paid_order(): void
    {
        config(['atutu.shop.shipping_fee' => 0]);

        $owner = User::factory()->create();
        $restaurant = $this->joinVendor($owner, ['name' => 'Shwe Kitchen']);
        $dish = $this->dish($owner, ['name' => 'Mohinga', 'price' => 2000]);

        $buyer = User::factory()->create();
        $this->addToCart($buyer, $dish);
        $this->fundWallet($buyer, 5000);
        $order = $this->checkout($buyer);

        $this->assertSame(Order::PAYMENT_PAID, $order->payment_status);

        Sanctum::actingAs($owner);
        $this->postJson('/api/vendor/restaurant/orders/'.$order->id.'/reject', [
            'reason' => 'Kitchen closed early',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', VendorShipment::STATUS_REJECTED);

        $order->refresh();
        $this->assertSame(Order::STATUS_CANCELLED, $order->status);
        $this->assertSame(Order::PAYMENT_REFUNDED, $order->payment_status);

        $shipment = VendorShipment::query()
            ->where('order_id', $order->id)
            ->where('vendor_id', $restaurant->id)
            ->firstOrFail();
        $this->assertSame(VendorShipment::STATUS_REJECTED, $shipment->status);
        $this->assertSame('Kitchen closed early', $shipment->rejection_reason);
        $this->assertNotNull($shipment->rejected_at);
    }

    public function test_closed_restaurant_cannot_take_new_orders(): void
    {
        config(['atutu.shop.shipping_fee' => 0]);

        $owner = User::factory()->create();
        $restaurant = $this->joinVendor($owner, ['name' => 'Shwe Kitchen']);
        $dish = $this->dish($owner, ['name' => 'Mohinga']);

        $buyer = User::factory()->create();
        $this->addToCart($buyer, $dish);

        $restaurant->forceFill(['accepts_orders' => false])->save();

        Sanctum::actingAs($buyer);
        $this->postJson('/api/orders', [
            'shipping_address' => [
                'name' => 'Aung Aung',
                'phone' => '09777777777',
                'address' => 'No. 12, Bogyoke Road',
                'city' => 'Yangon',
            ],
            'use_wallet' => false,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('cart');
    }

    public function test_restaurant_menu_stays_out_of_the_shop_catalog(): void
    {
        $owner = User::factory()->create();
        $this->joinVendor($owner, ['name' => 'Shwe Kitchen']);
        $category = $this->menuCategory($owner, ['name' => 'Mains']);
        $this->dish($owner, ['name' => 'Mohinga', 'shop_category_id' => $category]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/shop/products?limit=50')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->getJson('/api/shop/categories')
            ->assertOk()
            ->assertJsonMissing(['name' => 'Mains']);
    }

    public function test_admin_restaurant_console_lists_and_shows_restaurants(): void
    {
        $owner = User::factory()->create();
        $restaurant = $this->joinVendor($owner, ['name' => 'Shwe Kitchen']);
        $this->restaurantBusiness($restaurant);
        $this->dish($owner, ['name' => 'Mohinga']);

        $this->actingAs(User::factory()->admin()->create());

        $this->get(route('admin.restaurants.index'))
            ->assertOk()
            ->assertSee('Shwe Kitchen');

        $this->get(route('admin.restaurants.show', $restaurant))
            ->assertOk()
            ->assertSee('Mohinga')
            ->assertSee('Free delivery over')
            ->assertSee('Cuisines');
    }

    public function test_restaurant_discovery_filters_by_cuisine_rating_eta_and_fee(): void
    {
        $shwe = $this->joinVendor(User::factory()->create(), [
            'name' => 'Shwe Kitchen',
            'cuisines' => ['Burmese', 'Thai'],
            'delivery_minutes' => 25,
            'shipping_fee' => 300,
            'is_featured' => true,
        ]);
        $this->restaurantBusiness($shwe, ['rating' => 4.6]);

        $bangkok = $this->joinVendor(User::factory()->create(), [
            'name' => 'Bangkok Garden',
            'cuisines' => ['Thai'],
            'preparation_minutes' => 45,
            'delivery_minutes' => null,
            'shipping_fee' => 0,
        ]);
        $this->restaurantBusiness($bangkok, ['rating' => 3.2]);

        $sakura = $this->joinVendor(User::factory()->create(), [
            'name' => 'Sakura Sushi',
            'cuisines' => ['Japanese'],
            'delivery_minutes' => 20,
            'shipping_fee' => 500,
        ]);
        $this->restaurantBusiness($sakura, ['rating' => 4.9]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/restaurants/cuisines')
            ->assertOk()
            ->assertJsonFragment(['name' => 'Thai', 'count' => 2])
            ->assertJsonFragment(['name' => 'Japanese', 'count' => 1]);

        $this->getJson('/api/restaurants?cuisine=Japanese')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $sakura->id)
            ->assertJsonPath('data.0.cuisines.0', 'Japanese');

        $this->getJson('/api/restaurants?min_rating=4.5')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonFragment(['id' => $sakura->id])
            ->assertJsonFragment(['id' => $shwe->id]);

        $this->getJson('/api/restaurants?max_delivery_minutes=25')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonFragment(['id' => $sakura->id])
            ->assertJsonFragment(['id' => $shwe->id]);

        $this->getJson('/api/restaurants?max_delivery_fee=0')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $bangkok->id)
            ->assertJsonPath('data.0.delivery_fee', 0);

        $this->getJson('/api/restaurants?sort=eta')
            ->assertOk()
            ->assertJsonPath('data.0.id', $sakura->id)
            ->assertJsonPath('data.1.id', $shwe->id);

        $this->getJson('/api/restaurants?featured=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $shwe->id)
            ->assertJsonPath('data.0.is_featured', true);
    }

    public function test_restaurant_offers_and_pagination(): void
    {
        $alpha = $this->joinVendor(User::factory()->create(), ['name' => 'Alpha Kitchen']);
        $this->restaurantBusiness($alpha);
        $beta = $this->joinVendor(User::factory()->create(), ['name' => 'Beta Kitchen']);
        $this->restaurantBusiness($beta);

        Coupon::query()->create([
            'code' => 'ALPHA10',
            'name' => 'Alpha 10% off',
            'issuer' => Coupon::ISSUER_VENDOR,
            'vendor_id' => $alpha->id,
            'type' => Coupon::TYPE_PERCENT,
            'value' => 10,
            'applies_to' => Coupon::APPLIES_VENDOR,
            'is_active' => true,
        ]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/restaurants?offers=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $alpha->id)
            ->assertJsonPath('data.0.has_offers', true)
            ->assertJsonPath('filters.offers', true);

        Coupon::query()->create([
            'code' => 'PLATFORM20',
            'name' => '20% off everywhere',
            'issuer' => Coupon::ISSUER_PLATFORM,
            'type' => Coupon::TYPE_PERCENT,
            'value' => 20,
            'applies_to' => Coupon::APPLIES_ALL,
            'is_active' => true,
        ]);

        $this->getJson('/api/restaurants?offers=1')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->getJson('/api/restaurants?page=1&limit=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('total', 2)
            ->assertJsonPath('page', 1)
            ->assertJsonPath('has_more', true);

        $this->getJson('/api/restaurants?page=2&limit=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('page', 2)
            ->assertJsonPath('has_more', false);
    }

    public function test_dish_search_spans_restaurants_and_marks_bestsellers(): void
    {
        $first = User::factory()->create();
        $firstVendor = $this->joinVendor($first, ['name' => 'Shwe Kitchen', 'delivery_minutes' => 25]);
        $mohinga = $this->dish($first, ['name' => 'Mohinga', 'price' => 2000]);
        $mohinga->forceFill(['is_featured' => true])->save();
        $this->dish($first, ['name' => 'Tea Leaf Salad', 'price' => 1500]);

        $second = User::factory()->create();
        $secondVendor = $this->joinVendor($second, ['name' => 'Mandalay Kitchen']);
        $this->dish($second, ['name' => 'Thai Mohinga', 'price' => 3500]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/restaurants/dishes?q=Mohinga')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.product.id', $mohinga->id)
            ->assertJsonPath('data.0.product.is_bestseller', true)
            ->assertJsonPath('data.0.restaurant.id', $firstVendor->id)
            ->assertJsonPath('data.0.restaurant.delivery_minutes', 25)
            ->assertJsonPath('data.1.restaurant.id', $secondVendor->id);

        $this->getJson('/api/restaurants/dishes?bestsellers=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.product.name', 'Mohinga');
    }

    public function test_vendor_manages_dish_option_groups_and_options(): void
    {
        $owner = User::factory()->create();
        $this->joinVendor($owner);
        $product = $this->dish($owner, ['name' => 'Mohinga']);

        Sanctum::actingAs($owner);

        $group = $this->postJson('/api/vendor/products/'.$product->id.'/option-groups', [
            'name' => 'Size',
            'min_select' => 1,
            'max_select' => 1,
            'is_required' => true,
        ])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Size')
            ->assertJsonPath('data.min_select', 1)
            ->json('data');

        $regular = $this->postJson('/api/vendor/products/'.$product->id.'/option-groups/'.$group['id'].'/options', [
            'name' => 'Regular',
            'price_delta' => 0,
            'is_default' => true,
        ])->assertCreated()->json('data');

        $large = $this->postJson('/api/vendor/products/'.$product->id.'/option-groups/'.$group['id'].'/options', [
            'name' => 'Large',
            'price_delta' => 500,
            'is_default' => true,
        ])->assertCreated()->json('data');

        $this->patchJson('/api/vendor/products/'.$product->id.'/option-groups/'.$group['id'].'/options/'.$regular['id'], [
            'is_default' => true,
        ])
            ->assertOk()
            ->assertJsonPath('data.is_default', true);

        $defaults = collect($this->getJson('/api/vendor/products/'.$product->id.'/option-groups')
            ->assertOk()
            ->json('data.0.options'))
            ->where('is_default', true);

        $this->assertCount(1, $defaults);
        $this->assertSame($regular['id'], $defaults->first()['id']);

        $rival = User::factory()->create();
        $this->joinVendor($rival, ['name' => 'Rival Kitchen']);
        Sanctum::actingAs($rival);

        $this->patchJson('/api/vendor/products/'.$product->id.'/option-groups/'.$group['id'], ['name' => 'Stolen'])
            ->assertNotFound();
        $this->deleteJson('/api/vendor/products/'.$product->id.'/option-groups/'.$group['id'].'/options/'.$large['id'])
            ->assertNotFound();

        Sanctum::actingAs($owner);

        $this->postJson('/api/vendor/products/'.$product->id.'/option-groups', ['name' => 'Spice'])
            ->assertCreated();

        $this->getJson('/api/vendor/products/'.$product->id.'/option-groups')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/restaurants/'.$product->vendor->slug)
            ->assertOk()
            ->assertJsonPath('uncategorized.0.has_options', true)
            ->assertJsonPath('uncategorized.0.option_groups.0.name', 'Size')
            ->assertJsonPath('uncategorized.0.option_groups.0.options.1.price_delta', 500);
    }

    public function test_dish_options_are_priced_on_the_cart_order_and_reorder(): void
    {
        $owner = User::factory()->create();
        $this->joinVendor($owner, ['name' => 'Shwe Kitchen', 'shipping_fee' => 300]);
        $product = $this->dish($owner, ['name' => 'Mohinga', 'price' => 2000]);

        Sanctum::actingAs($owner);
        $size = $this->postJson('/api/vendor/products/'.$product->id.'/option-groups', [
            'name' => 'Size',
            'min_select' => 1,
            'max_select' => 1,
            'is_required' => true,
        ])->assertCreated()->json('data');
        $this->postJson('/api/vendor/products/'.$product->id.'/option-groups/'.$size['id'].'/options', [
            'name' => 'Regular',
            'price_delta' => 0,
        ])->assertCreated();
        $large = $this->postJson('/api/vendor/products/'.$product->id.'/option-groups/'.$size['id'].'/options', [
            'name' => 'Large',
            'price_delta' => 500,
        ])->assertCreated()->json('data');

        $extras = $this->postJson('/api/vendor/products/'.$product->id.'/option-groups', [
            'name' => 'Extras',
            'max_select' => 2,
        ])->assertCreated()->json('data');
        $egg = $this->postJson('/api/vendor/products/'.$product->id.'/option-groups/'.$extras['id'].'/options', [
            'name' => 'Egg',
            'price_delta' => 300,
        ])->assertCreated()->json('data');

        $buyer = User::factory()->create();
        Sanctum::actingAs($buyer);

        $this->postJson('/api/shop/cart', ['product_id' => $product->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('options');

        $this->postJson('/api/shop/cart', [
            'product_id' => $product->id,
            'options' => [$large['id'], $egg['id']],
        ])
            ->assertOk()
            ->assertJsonPath('item_count', 1)
            ->assertJsonPath('items.0.unit_price', 2800)
            ->assertJsonPath('items.0.options_total', 800)
            ->assertJsonPath('items.0.option_label', 'Large, Egg');

        $this->postJson('/api/shop/checkout/quote')
            ->assertOk()
            ->assertJsonPath('data.lines.0.unit_price', 2800)
            ->assertJsonPath('data.lines.0.option_label', 'Large, Egg')
            ->assertJsonPath('data.subtotal', 2800);

        $this->fundWallet($buyer, 6000);
        $order = $this->checkout($buyer);

        $item = $order->items()->firstOrFail();
        $this->assertSame(2800, (int) $item->line_total);
        $this->assertSame(
            ['Large', 'Egg'],
            collect($item->options)->pluck('name')->all(),
        );

        $this->postJson('/api/orders/'.$order->id.'/reorder')
            ->assertOk()
            ->assertJsonPath('item_count', 1)
            ->assertJsonPath('items.0.option_label', 'Large, Egg')
            ->assertJsonPath('items.0.options_total', 800);

        $this->postJson('/api/shop/cart', [
            'product_id' => $product->id,
            'options' => [$large['id']],
        ])
            ->assertOk()
            ->assertJsonPath('item_count', 2);
    }

    public function test_restaurant_show_exposes_favourites_and_vouchers(): void
    {
        $owner = User::factory()->create();
        $vendor = $this->joinVendor($owner, [
            'name' => 'Shwe Kitchen',
            'cuisines' => ['Burmese'],
            'delivery_minutes' => 30,
        ]);
        $this->restaurantBusiness($vendor);

        Coupon::query()->create([
            'code' => 'KITCHEN10',
            'name' => 'Kitchen welcome',
            'description' => 'Save on your first meal',
            'type' => Coupon::TYPE_PERCENT,
            'value' => 10,
            'min_subtotal' => 2000,
            'applies_to' => Coupon::APPLIES_VENDOR,
            'vendor_id' => $vendor->id,
            'is_active' => true,
        ]);

        $buyer = User::factory()->create();
        Sanctum::actingAs($buyer);

        $this->postJson('/api/shop/vendors/'.$vendor->id.'/follow')
            ->assertCreated()
            ->assertJsonPath('following', true);

        $this->getJson('/api/restaurants')
            ->assertOk()
            ->assertJsonPath('data.0.is_favorite', true)
            ->assertJsonPath('data.0.followers_count', 1)
            ->assertJsonPath('data.0.offer_label', '10% off');

        $this->getJson('/api/restaurants/'.$vendor->slug)
            ->assertOk()
            ->assertJsonPath('restaurant.is_favorite', true)
            ->assertJsonPath('restaurant.delivery_minutes', 30)
            ->assertJsonPath('restaurant.free_delivery_threshold', null)
            ->assertJsonPath('vouchers.0.code', 'KITCHEN10')
            ->assertJsonPath('vouchers.0.label', '10% off')
            ->assertJsonPath('vouchers.0.min_subtotal', 2000);

        $this->deleteJson('/api/shop/vendors/'.$vendor->id.'/follow')
            ->assertOk()
            ->assertJsonPath('following', false);

        $this->getJson('/api/restaurants')
            ->assertOk()
            ->assertJsonPath('data.0.is_favorite', false)
            ->assertJsonPath('data.0.followers_count', 0);
    }

    public function test_vendor_restaurant_settings_flow_into_discovery(): void
    {
        $owner = User::factory()->create();
        $vendor = $this->joinVendor($owner, ['name' => 'Shwe Kitchen']);
        $this->restaurantBusiness($vendor);

        Sanctum::actingAs($owner);

        $this->patchJson('/api/vendor/restaurant', [
            'cuisines' => 'Burmese, Thai, Burmese',
            'delivery_minutes' => 22,
            'free_shipping_threshold' => 5000,
            'shipping_fee' => 400,
        ])
            ->assertOk()
            ->assertJsonPath('data.cuisines', ['Burmese', 'Thai'])
            ->assertJsonPath('data.delivery_minutes', 22)
            ->assertJsonPath('data.free_shipping_threshold', 5000);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/restaurants')
            ->assertOk()
            ->assertJsonPath('data.0.cuisines.1', 'Thai')
            ->assertJsonPath('data.0.delivery_minutes', 22)
            ->assertJsonPath('data.0.delivery_fee', 400)
            ->assertJsonPath('data.0.free_delivery_threshold', 5000);
    }

    public function test_kitchen_queue_lists_option_labels_and_waiting_time(): void
    {
        config(['atutu.shop.shipping_fee' => 0]);

        $owner = User::factory()->create();
        $restaurant = $this->joinVendor($owner, ['name' => 'Shwe Kitchen']);
        $product = $this->dish($owner, ['name' => 'Mohinga', 'price' => 2000]);

        Sanctum::actingAs($owner);
        $size = $this->postJson('/api/vendor/products/'.$product->id.'/option-groups', [
            'name' => 'Size',
            'min_select' => 1,
            'max_select' => 1,
            'is_required' => true,
        ])->assertCreated()->json('data');
        $large = $this->postJson('/api/vendor/products/'.$product->id.'/option-groups/'.$size['id'].'/options', [
            'name' => 'Large',
            'price_delta' => 500,
        ])->assertCreated()->json('data');

        $buyer = User::factory()->create();
        $this->addToCart($buyer, $product, 1, ['options' => [$large['id']]]);
        $this->fundWallet($buyer, 6000);
        $order = $this->checkout($buyer);

        Sanctum::actingAs($owner);
        $this->getJson('/api/vendor/restaurant/orders')
            ->assertOk()
            ->assertJsonPath('data.0.order_id', $order->id)
            ->assertJsonPath('data.0.items.0.option_label', 'Large')
            ->assertJsonPath('data.0.items.0.name', 'Mohinga')
            ->assertJsonStructure([
                'data' => [
                    ['waiting_minutes', 'items' => [['option_label', 'options']]],
                ],
            ]);
    }
}
