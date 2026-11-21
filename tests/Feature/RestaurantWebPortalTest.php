<?php

namespace Tests\Feature;

use App\Modules\MiniApps\Models\Business;
use App\Modules\MiniApps\Models\BusinessReview;
use App\Modules\Shop\Models\Coupon;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ShopCategory;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Shop\Models\VendorShipment;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RestaurantWebPortalTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function joinVendor(User $user, array $attributes = []): Vendor
    {
        $name = (string) ($attributes['name'] ?? 'Shwe Kitchen');
        $slug = Str::slug($name) ?: 'restaurant';
        $suffix = 2;

        while (Vendor::query()->where('slug', $slug)->exists()) {
            $slug = Str::slug($name).'-'.$suffix++;
        }

        return Vendor::query()->create(array_merge([
            'user_id' => $user->id,
            'name' => $name,
            'slug' => $slug,
            'phone' => '09123456789',
            'address' => 'No. 12, Bogyoke Road',
            'city' => 'Yangon',
            'payout_method' => Vendor::PAYOUT_WALLET,
            'status' => Vendor::STATUS_ACTIVE,
            'vendor_type' => Vendor::TYPE_RESTAURANT,
            'accepts_orders' => true,
            'preparation_minutes' => 15,
            'min_order_amount' => 0,
            'pickup_enabled' => true,
            'delivery_enabled' => true,
            'shipping_fee' => 0,
            'commission_rate' => 10,
            'seller_policy_accepted_at' => now(),
            'application_submitted_at' => now(),
            'approved_at' => now(),
        ], $attributes));
    }

    private function restaurantBusiness(Vendor $vendor, array $attributes = []): Business
    {
        $business = Business::query()->create(array_merge([
            'name' => $vendor->name,
            'slug' => 'business-'.$vendor->id,
            'category' => Business::CATEGORY_RESTAURANT,
            'rating' => 4.4,
            'is_active' => true,
        ], $attributes));

        $vendor->businesses()->attach($business->id);

        return $business;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function product(Vendor $vendor, array $attributes = []): Product
    {
        $name = (string) ($attributes['name'] ?? 'Mohinga');

        return Product::query()->create(array_merge([
            'vendor_id' => $vendor->id,
            'name' => $name,
            'slug' => (Str::slug($name) ?: 'dish').'-'.$vendor->id,
            'description' => 'Slow-cooked catfish broth',
            'price' => 2000,
            'currency' => 'ATT',
            'product_type' => Product::TYPE_PHYSICAL,
            'condition' => Product::CONDITION_NEW,
            'stock_quantity' => 0,
            'track_stock' => false,
            'is_active' => true,
        ], $attributes));
    }

    private function addToCart(User $buyer, Product $product): void
    {
        Sanctum::actingAs($buyer);

        $this->postJson('/api/shop/cart', [
            'product_id' => $product->id,
            'quantity' => 1,
        ])->assertOk();
    }

    private function fundWallet(User $user, int $amount): void
    {
        Sanctum::actingAs($user);

        $method = (int) $this->postJson('/api/payment-methods', [
            'type' => 'card',
            'card_number' => '4242424242424242',
            'exp_month' => 12,
            'exp_year' => now()->year + 2,
            'cvv' => '123',
        ])->assertCreated()->json('id');

        $this->postJson('/api/wallet/topups', [
            'amount' => $amount,
            'payment_method_id' => $method,
        ])->assertCreated();
    }

    private function paidOrder(User $buyer, Vendor $vendor): Order
    {
        $product = $this->product($vendor);

        $this->addToCart($buyer, $product);
        $this->fundWallet($buyer, 5000);

        Sanctum::actingAs($buyer);

        $id = (int) $this->postJson('/api/orders', [
            'shipping_address' => [
                'name' => 'Aung Aung',
                'phone' => '09777777777',
                'address' => 'No. 12, Bogyoke Road',
                'city' => 'Yangon',
            ],
            'use_wallet' => true,
        ])->assertCreated()->json('id');

        return Order::query()->findOrFail($id);
    }

    public function test_partner_portal_requires_a_restaurant_session(): void
    {
        $this->get('/partner')->assertRedirect(route('partner.login'));

        $shopkeeper = User::factory()->create();
        $this->joinVendor($shopkeeper, ['name' => 'Corner Shop', 'vendor_type' => Vendor::TYPE_SHOP]);

        $this->actingAs($shopkeeper)
            ->get('/partner')
            ->assertRedirect(route('partner.login'));

        $this->assertGuest();
    }

    public function test_restaurant_owner_signs_in_with_a_phone_otp(): void
    {
        config(['atutu.otp.fallback_code' => '424242']);

        $owner = User::factory()->create(['phone' => '+959777777777']);
        $this->joinVendor($owner);

        $this->post('/partner/login', [
            'phone' => '09777777777',
            'code' => '424242',
        ])->assertRedirect(route('partner.dashboard'));

        $this->assertAuthenticatedAs($owner);

        $this->get('/partner')->assertOk()->assertSee('Order queue');
    }

    public function test_partner_login_rejects_accounts_without_an_active_restaurant(): void
    {
        config(['atutu.otp.fallback_code' => '424242']);

        $customer = User::factory()->create(['phone' => '+959666666666']);

        $this->from('/partner/login')
            ->post('/partner/login', [
                'phone' => '09666666666',
                'code' => '424242',
            ])
            ->assertRedirect('/partner/login')
            ->assertSessionHasErrors('code');

        $this->assertGuest();
        $this->assertNull($customer->vendor);
    }

    public function test_partner_kitchen_moves_paid_orders_and_blocks_rivals(): void
    {
        $owner = User::factory()->create();
        $restaurant = $this->joinVendor($owner);
        $order = $this->paidOrder(User::factory()->create(), $restaurant);

        $this->actingAs($owner)
            ->get('/partner')
            ->assertOk()
            ->assertSee($order->number);

        $this->actingAs($owner)
            ->post(route('partner.orders.status', $order), ['status' => 'accepted'])
            ->assertRedirect();

        $this->assertSame(VendorShipment::STATUS_ACCEPTED, VendorShipment::query()
            ->where('order_id', $order->id)
            ->where('vendor_id', $restaurant->id)
            ->value('status'));

        $rival = User::factory()->create();
        $this->joinVendor($rival, ['name' => 'Rival Kitchen']);

        $this->actingAs($rival)
            ->post(route('partner.orders.status', $order), ['status' => 'preparing'])
            ->assertNotFound();
    }

    public function test_partner_manages_menu_categories_dishes_and_options(): void
    {
        $owner = User::factory()->create();
        $restaurant = $this->joinVendor($owner);

        $this->actingAs($owner)
            ->post(route('partner.menu.categories.store'), ['name' => 'Mains'])
            ->assertRedirect();

        $category = ShopCategory::query()->where('vendor_id', $restaurant->id)->firstOrFail();

        $this->actingAs($owner)
            ->post(route('partner.menu.dishes.store'), [
                'name' => 'Mohinga',
                'price' => 2500,
                'category_id' => $category->id,
            ])
            ->assertRedirect();

        $dish = Product::query()->where('vendor_id', $restaurant->id)->firstOrFail();
        $this->assertSame($category->id, $dish->shop_category_id);
        $this->assertFalse($dish->track_stock);

        $this->actingAs($owner)
            ->post(route('partner.menu.groups.store', $dish), [
                'name' => 'Size',
                'min_select' => 1,
                'max_select' => 1,
                'is_required' => 1,
            ])
            ->assertRedirect();

        $group = $dish->optionGroups()->firstOrFail();

        $this->actingAs($owner)
            ->post(route('partner.menu.options.store', [$dish, $group]), [
                'name' => 'Large',
                'price_delta' => 500,
                'is_active' => 1,
            ])
            ->assertRedirect();

        $this->assertSame(500, (int) $group->options()->value('price_delta'));

        $rival = User::factory()->create();
        $this->joinVendor($rival, ['name' => 'Rival Kitchen']);

        $this->actingAs($rival)
            ->get(route('partner.menu.options', $dish))
            ->assertNotFound();
    }

    public function test_partner_updates_restaurant_settings_and_accepting_state(): void
    {
        $owner = User::factory()->create();
        $restaurant = $this->joinVendor($owner);

        $this->actingAs($owner)
            ->put(route('partner.settings.update'), [
                'accepts_orders' => 0,
                'preparation_minutes' => 25,
                'min_order_amount' => 3000,
                'pickup_enabled' => 1,
                'delivery_enabled' => 1,
                'shipping_fee' => 400,
                'free_shipping_threshold' => 8000,
                'delivery_minutes' => 40,
                'cuisines' => 'Burmese, Thai, Burmese',
                'delivery_note' => 'Call on arrival',
            ])
            ->assertRedirect();

        $restaurant->refresh();
        $this->assertFalse($restaurant->accepts_orders);
        $this->assertSame(25, (int) $restaurant->preparation_minutes);
        $this->assertSame(['Burmese', 'Thai'], $restaurant->cuisineList());
        $this->assertSame('Call on arrival', $restaurant->delivery_note);

        $this->actingAs($owner)
            ->put(route('partner.settings.update'), [
                'pickup_enabled' => 0,
                'delivery_enabled' => 0,
            ])
            ->assertSessionHasErrors('pickup_enabled');

        $this->actingAs($owner)
            ->post(route('partner.accepting'))
            ->assertRedirect();

        $this->assertTrue($restaurant->refresh()->accepts_orders);
    }

    public function test_public_restaurant_page_is_shareable_without_login(): void
    {
        $owner = User::factory()->create();
        $restaurant = $this->joinVendor($owner, [
            'name' => 'Shwe Kitchen',
            'cuisines' => ['Burmese'],
            'description' => 'Home-style noodles',
        ]);
        $this->restaurantBusiness($restaurant);
        $this->product($restaurant);
        $this->product($restaurant, ['name' => 'Tea Leaf Salad']);

        Coupon::query()->create([
            'code' => 'SHWE10',
            'name' => 'Shwe welcome',
            'type' => Coupon::TYPE_PERCENT,
            'value' => 10,
            'min_subtotal' => 0,
            'applies_to' => Coupon::APPLIES_VENDOR,
            'vendor_id' => $restaurant->id,
            'is_active' => true,
        ]);

        $this->get(route('restaurants.public', $restaurant->slug))
            ->assertOk()
            ->assertSee('Shwe Kitchen')
            ->assertSee('Mohinga')
            ->assertSee('Tea Leaf Salad')
            ->assertSee('SHWE10')
            ->assertSee('Order now')
            ->assertSee('application/ld+json', false)
            ->assertSee('?restaurant='.$restaurant->slug, false);

        $this->get('/r/does-not-exist')->assertNotFound();
    }

    public function test_admin_creates_a_restaurant_for_an_existing_account(): void
    {
        $owner = User::factory()->create(['phone' => '+959555555555']);
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->post(route('admin.restaurants.store'), [
                'owner_phone' => '09555555555',
                'name' => 'Mandalay Kitchen',
                'cuisines' => 'Burmese, Shan',
                'city' => 'Mandalay',
                'preparation_minutes' => 18,
            ])
            ->assertRedirect();

        $restaurant = Vendor::query()->where('user_id', $owner->id)->firstOrFail();
        $this->assertTrue($restaurant->isRestaurant());
        $this->assertTrue($restaurant->isActive());
        $this->assertSame(['Burmese', 'Shan'], $restaurant->cuisineList());

        $this->actingAs($admin)
            ->post(route('admin.restaurants.store'), [
                'owner_phone' => '09555555555',
                'name' => 'Duplicate Kitchen',
            ])
            ->assertSessionHasErrors('owner_phone');
    }

    public function test_admin_manages_options_vouchers_and_reviews(): void
    {
        $owner = User::factory()->create();
        $restaurant = $this->joinVendor($owner);
        $business = $this->restaurantBusiness($restaurant);
        $product = $this->product($restaurant);
        $admin = User::factory()->admin()->create();

        $customer = User::factory()->create();
        $review = BusinessReview::query()->create([
            'business_id' => $business->id,
            'user_id' => $customer->id,
            'rating' => 5,
            'comment' => 'Best mohinga in town',
        ]);

        $this->actingAs($admin)
            ->post(route('admin.restaurants.products.groups.store', [$restaurant, $product]), [
                'name' => 'Size',
                'min_select' => 1,
                'max_select' => 1,
                'is_required' => 1,
            ])
            ->assertRedirect();

        $group = $product->optionGroups()->firstOrFail();

        $this->actingAs($admin)
            ->post(route('admin.restaurants.products.options.store', [$restaurant, $product, $group]), [
                'name' => 'Large',
                'price_delta' => 700,
                'is_active' => 1,
            ])
            ->assertRedirect();

        $this->assertSame(700, (int) $group->options()->value('price_delta'));

        $this->actingAs($admin)
            ->get(route('admin.restaurants.show', $restaurant))
            ->assertOk()
            ->assertSee('Best mohinga in town')
            ->assertSee('Vouchers');

        $this->actingAs($admin)
            ->delete(route('admin.restaurants.reviews.destroy', [$restaurant, $review]))
            ->assertRedirect();

        $this->assertNull(BusinessReview::query()->find($review->id));

        $this->actingAs($admin)
            ->get(route('admin.restaurants.edit', $restaurant))
            ->assertOk()
            ->assertSee('Restaurant profile');
    }
}
