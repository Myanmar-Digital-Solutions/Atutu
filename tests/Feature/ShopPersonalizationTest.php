<?php

namespace Tests\Feature;

use App\Modules\BusinessAccounts\Models\BusinessPlan;
use App\Modules\BusinessAccounts\Models\BusinessSubscription;
use App\Modules\Memberships\Models\LoyaltyAccount;
use App\Modules\Memberships\Models\MembershipPlan;
use App\Modules\Memberships\Models\MembershipSubscription;
use App\Modules\Shop\Models\Coupon;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\OrderItem;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ProductView;
use App\Modules\Shop\Models\ShopCategory;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ShopPersonalizationTest extends TestCase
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

    private function vendor(User $user, array $attributes = []): Vendor
    {
        return Vendor::query()->create(array_merge([
            'user_id' => $user->id,
            'name' => 'Golden Tea House',
            'slug' => 'golden-tea-'.uniqid(),
            'status' => Vendor::STATUS_ACTIVE,
            'commission_rate' => 10,
        ], $attributes));
    }

    private function coupon(array $attributes = []): Coupon
    {
        return Coupon::query()->create(array_merge([
            'code' => 'SAVE20',
            'name' => 'Save 20%',
            'type' => Coupon::TYPE_PERCENT,
            'value' => 20,
            'min_subtotal' => 1000,
            'max_discount' => 1000,
            'per_user_limit' => 1,
            'applies_to' => Coupon::APPLIES_ALL,
            'is_active' => true,
        ], $attributes));
    }

    private function membershipPlan(array $attributes = []): MembershipPlan
    {
        return MembershipPlan::query()->create(array_merge([
            'name' => 'Atutu Pro',
            'slug' => 'atutu-pro-'.uniqid(),
            'price' => 3000,
            'currency' => 'ATT',
            'duration_days' => 30,
            'trial_days' => 0,
            'discount_percent' => 10,
            'min_spend_for_discount' => 0,
            'max_discount_amount' => null,
            'yearly_discount_percent' => 17,
            'tier_level' => 1,
            'free_shipping' => true,
            'points_multiplier' => 2,
            'position' => 0,
            'is_active' => true,
            'is_featured' => false,
        ], $attributes));
    }

    private function membership(User $user, MembershipPlan $plan): MembershipSubscription
    {
        return MembershipSubscription::query()->create([
            'user_id' => $user->id,
            'membership_plan_id' => $plan->id,
            'status' => MembershipSubscription::STATUS_ACTIVE,
            'billing_cycle' => MembershipPlan::CYCLE_MONTHLY,
            'period_days' => 30,
            'price_paid' => $plan->price,
            'currency' => $plan->currency,
            'starts_at' => now(),
            'ends_at' => now()->addDays(30),
            'auto_renew' => false,
        ]);
    }

    private function businessSubscription(User $seller, Vendor $vendor, BusinessPlan $plan): BusinessSubscription
    {
        return BusinessSubscription::query()->create([
            'user_id' => $seller->id,
            'vendor_id' => $vendor->id,
            'business_plan_id' => $plan->id,
            'status' => BusinessSubscription::STATUS_ACTIVE,
            'price_paid' => $plan->price,
            'currency' => 'ATT',
            'starts_at' => now(),
            'ends_at' => now()->addDays(30),
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function addressBody(array $attributes = []): array
    {
        return array_merge([
            'label' => 'Home',
            'name' => 'Aung Aung',
            'phone' => '09777777777',
            'address' => 'No. 12, Bogyoke Road',
            'city' => 'Yangon',
        ], $attributes);
    }

    public function test_address_book_crud_promotes_a_new_default_when_one_is_deleted(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->getJson('/api/addresses')->assertOk()->assertJsonCount(0, 'data');

        $first = $this->postJson('/api/addresses', $this->addressBody(['label' => 'Home']))
            ->assertCreated()
            ->assertJsonPath('is_default', true)
            ->json();

        $second = $this->postJson('/api/addresses', $this->addressBody([
            'label' => 'Office',
            'address' => 'No. 5, Sule Road',
            'is_default' => false,
        ]))->assertCreated()->assertJsonPath('is_default', false)->json();

        $this->postJson("/api/addresses/{$second['id']}/default")
            ->assertOk()
            ->assertJsonPath('is_default', true);

        $this->assertFalse((bool) $this->getJson('/api/addresses')->json('data.1.is_default'));
        $this->assertTrue((bool) $this->getJson('/api/addresses')->json('data.0.is_default'));

        $this->patchJson("/api/addresses/{$second['id']}", $this->addressBody([
            'label' => 'Warehouse',
            'address' => 'No. 9, Lanmadaw Road',
            'is_default' => true,
        ]))->assertOk()->assertJsonPath('label', 'Warehouse');

        $this->deleteJson("/api/addresses/{$second['id']}")->assertNoContent();

        $remaining = $this->getJson('/api/addresses')->json('data');
        $this->assertCount(1, $remaining);
        $this->assertSame($first['id'], $remaining[0]['id']);
        $this->assertTrue($remaining[0]['is_default']);
    }

    public function test_another_customer_cannot_touch_a_saved_address(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();

        Sanctum::actingAs($owner);
        $address = $this->postJson('/api/addresses', $this->addressBody())->assertCreated()->json();

        Sanctum::actingAs($other);
        $this->patchJson("/api/addresses/{$address['id']}", $this->addressBody())->assertNotFound();
        $this->deleteJson("/api/addresses/{$address['id']}")->assertNotFound();
        $this->postJson("/api/addresses/{$address['id']}/default")->assertNotFound();
    }

    public function test_checkout_can_use_a_saved_address_and_persist_a_new_one(): void
    {
        $user = User::factory()->create();
        $product = $this->product(['stock_quantity' => 10]);
        Sanctum::actingAs($user);

        $saved = $this->postJson('/api/addresses', $this->addressBody())->assertCreated()->json();

        $this->postJson('/api/shop/cart', ['product_id' => $product->id, 'quantity' => 1])->assertOk();
        $order = $this->postJson('/api/orders', [
            'shipping_address_id' => $saved['id'],
        ])->assertCreated()->json();

        $this->assertSame($saved['id'], $order['shipping_address_id']);
        $this->assertSame('No. 12, Bogyoke Road', $order['shipping_address']['address']);

        $this->postJson('/api/shop/cart', ['product_id' => $product->id, 'quantity' => 1])->assertOk();
        $this->postJson('/api/orders', [
            'shipping_address' => $this->addressBody([
                'label' => null,
                'address' => 'No. 44, Pansodan Road',
                'city' => 'Mandalay',
            ]),
            'save_address' => true,
        ])->assertCreated();

        $this->assertDatabaseHas('user_addresses', [
            'user_id' => $user->id,
            'address' => 'No. 44, Pansodan Road',
        ]);
        $this->assertSame(2, $user->addresses()->count());
    }

    public function test_shop_account_exposes_membership_points_and_seller_entitlements(): void
    {
        $user = User::factory()->create();
        $plan = $this->membershipPlan();
        $this->membership($user, $plan);

        LoyaltyAccount::query()->create([
            'user_id' => $user->id,
            'points_balance' => 750,
            'lifetime_points' => 1200,
            'lifetime_spend' => 25000,
        ]);

        $this->coupon();
        $this->coupon(['code' => 'MEMBERSONLY', 'members_only' => true]);

        Sanctum::actingAs($user);

        $account = $this->getJson('/api/shop/account')->assertOk()->json('data');

        $this->assertSame('Atutu Pro', $account['membership']['name']);
        $this->assertTrue($account['membership']['free_shipping']);
        $this->assertSame(750, $account['loyalty']['points_balance']);
        $this->assertSame(2.0, (float) $account['loyalty']['points_multiplier']);
        $this->assertArrayHasKey('tier', $account['loyalty']);
        $this->assertNull($account['seller']);
        $this->assertSame(
            ['MEMBERSONLY', 'SAVE20'],
            collect($account['coupons'])->pluck('code')->sort()->values()->all(),
        );
    }

    public function test_member_only_coupons_are_hidden_and_rejected_for_non_members(): void
    {
        $user = User::factory()->create();
        $product = $this->product(['stock_quantity' => 10]);
        $this->coupon(['code' => 'MEMBERSONLY', 'members_only' => true]);

        Sanctum::actingAs($user);
        $this->postJson('/api/shop/cart', ['product_id' => $product->id, 'quantity' => 1])->assertOk();

        $this->getJson('/api/shop/coupons')->assertOk()->assertJsonCount(0, 'data');

        $this->postJson('/api/shop/checkout/quote', ['coupon_code' => 'MEMBERSONLY'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('coupon_code');

        $this->membership($user, $this->membershipPlan());

        $this->getJson('/api/shop/coupons')
            ->assertOk()
            ->assertJsonPath('data.0.code', 'MEMBERSONLY');

        $quote = $this->postJson('/api/shop/checkout/quote', ['coupon_code' => 'MEMBERSONLY'])
            ->assertOk()
            ->json('data');

        $this->assertSame('MEMBERSONLY', $quote['coupon']['code']);
        $this->assertGreaterThan(0, $quote['coupon_discount']);
    }

    public function test_recommendations_follow_browsing_and_purchase_history(): void
    {
        $user = User::factory()->create();
        $category = ShopCategory::query()->create([
            'name' => 'Bags',
            'slug' => 'bags-'.uniqid(),
            'position' => 0,
            'is_active' => true,
        ]);

        $viewed = $this->product(['name' => 'Viewed Wallet', 'shop_category_id' => $category->id]);
        $matching = $this->product(['name' => 'Matching Tote', 'shop_category_id' => $category->id]);
        $unrelated = $this->product(['name' => 'Garden Hose']);
        $bought = $this->product(['name' => 'Repeat Coffee']);

        ProductView::query()->create([
            'user_id' => $user->id,
            'product_id' => $viewed->id,
            'viewed_at' => now(),
        ]);

        $order = Order::query()->create([
            'user_id' => $user->id,
            'number' => 'ORD-'.uniqid(),
            'status' => Order::STATUS_COMPLETED,
            'payment_status' => Order::PAYMENT_PAID,
            'subtotal' => 2000,
            'total' => 2000,
            'currency' => 'ATT',
            'placed_at' => now(),
        ]);

        OrderItem::query()->create([
            'order_id' => $order->id,
            'product_id' => $bought->id,
            'name' => $bought->name,
            'unit_price' => 2000,
            'quantity' => 1,
            'line_total' => 2000,
            'commission_amount' => 0,
            'vendor_amount' => 2000,
        ]);

        Sanctum::actingAs($user);

        $data = $this->getJson('/api/shop/recommendations?limit=8')->assertOk()->json();

        $forYouIds = collect($data['for_you'])->pluck('id')->all();
        $this->assertContains($matching->id, $forYouIds);
        $this->assertNotContains($viewed->id, $forYouIds);
        $this->assertNotContains($bought->id, $forYouIds);
        $this->assertContains($unrelated->id, $forYouIds, 'Catalog padding keeps the rail full.');

        $buyAgainIds = collect($data['buy_again'])->pluck('id')->all();
        $this->assertSame([$bought->id], $buyAgainIds);
    }

    public function test_vendor_storefront_and_shop_home_surface_the_business_plan(): void
    {
        $seller = User::factory()->create();
        $buyer = User::factory()->create();
        $vendor = $this->vendor($seller, ['is_verified' => true]);

        $plan = BusinessPlan::query()->create([
            'name' => 'Business Pro',
            'slug' => 'business-pro-'.uniqid(),
            'price' => 15000,
            'currency' => 'ATT',
            'duration_days' => 30,
            'max_products' => 2,
            'broadcast_monthly_limit' => 4,
            'verified_badge' => true,
            'analytics' => true,
            'channel_slots' => 1,
            'perks' => ['Verified badge', 'Analytics'],
            'position' => 0,
            'is_active' => true,
        ]);

        $this->businessSubscription($seller, $vendor, $plan);

        $this->product(['vendor_id' => $vendor->id]);
        $this->product(['vendor_id' => $vendor->id]);

        Sanctum::actingAs($seller);
        $limits = $this->getJson('/api/vendor/products')->assertOk()->json('limits');
        $this->assertSame('Business Pro', $limits['plan']);
        $this->assertSame(2, $limits['products']);
        $this->assertSame(2, $limits['max_products']);
        $this->assertSame(0, $limits['remaining']);
        $this->assertFalse($limits['can_add_product']);
        $this->assertTrue($limits['analytics']);

        $this->getJson("/api/shop/vendors/{$vendor->id}")
            ->assertOk()
            ->assertJsonPath('data.business_account.plan.name', 'Business Pro')
            ->assertJsonPath('data.business_account.entitlements.verified_badge', true);

        Sanctum::actingAs($buyer);
        $topVendor = collect($this->getJson('/api/shop/home')->assertOk()->json('top_vendors'))
            ->firstWhere('id', $vendor->id);

        $this->assertNotNull($topVendor);
        $this->assertTrue($topVendor['is_verified']);
        $this->assertSame('Business Pro', $topVendor['business_plan']);
    }
}
