<?php

namespace Tests\Feature;

use App\Modules\BusinessAccounts\Models\BusinessAddon;
use App\Modules\BusinessAccounts\Models\BusinessAddonPurchase;
use App\Modules\BusinessAccounts\Models\BusinessBroadcast;
use App\Modules\BusinessAccounts\Models\BusinessPlan;
use App\Modules\BusinessAccounts\Models\BusinessSubscription;
use App\Modules\MiniApps\Models\Business;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\OrderItem;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BusinessAccountTest extends TestCase
{
    use RefreshDatabase;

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

    private function plan(array $attributes = []): BusinessPlan
    {
        return BusinessPlan::query()->create(array_merge([
            'name' => 'Business Pro',
            'slug' => 'business-pro-'.uniqid(),
            'price' => 15000,
            'currency' => 'ATT',
            'duration_days' => 30,
            'max_products' => 250,
            'broadcast_monthly_limit' => 4,
            'verified_badge' => true,
            'analytics' => true,
            'channel_slots' => 1,
            'perks' => ['Verified badge', 'Analytics'],
            'position' => 0,
            'is_active' => true,
        ], $attributes));
    }

    private function addon(string $effect, int $value, array $attributes = []): BusinessAddon
    {
        return BusinessAddon::query()->create(array_merge([
            'name' => ucfirst(str_replace('_', ' ', $effect)),
            'slug' => $effect.'-'.uniqid(),
            'price' => 5000,
            'currency' => 'ATT',
            'duration_days' => 30,
            'effect_key' => $effect,
            'effect_value' => $value,
            'position' => 0,
            'is_active' => true,
        ], $attributes));
    }

    private function fund(User $user, int $amount): void
    {
        app(WalletService::class)->credit($user, $amount, WalletTransaction::REASON_TOPUP);
    }

    private function orderFor(User $buyer, Vendor $vendor): Order
    {
        $order = Order::query()->create([
            'user_id' => $buyer->id,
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
            'vendor_id' => $vendor->id,
            'name' => 'Milk Tea',
            'unit_price' => 2000,
            'quantity' => 1,
            'line_total' => 2000,
            'commission_amount' => 200,
            'vendor_amount' => 1800,
            'payout_status' => OrderItem::PAYOUT_PENDING,
        ]);

        return $order;
    }

    public function test_seller_subscribes_to_a_business_plan_from_wallet(): void
    {
        $seller = User::factory()->create();
        $vendor = $this->vendor($seller);
        $plan = $this->plan();

        $this->fund($seller, 20000);
        Sanctum::actingAs($seller);

        $this->getJson('/api/business/account')
            ->assertOk()
            ->assertJsonPath('data.subscription', null)
            ->assertJsonPath('data.entitlements.verified_badge', false);

        $this->postJson('/api/business/account/subscribe', [
            'business_plan_id' => $plan->id,
        ])
            ->assertCreated()
            ->assertJsonPath('plan.id', $plan->id);

        $this->assertSame(5000, (int) Wallet::query()->where('user_id', $seller->id)->value('balance'));
        $this->assertTrue($vendor->refresh()->is_verified);
        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $seller->id,
            'reason' => WalletTransaction::REASON_BUSINESS_ACCOUNT,
            'amount' => 15000,
        ]);

        $this->getJson('/api/business/account')
            ->assertOk()
            ->assertJsonPath('data.subscription.plan.id', $plan->id)
            ->assertJsonPath('data.entitlements.max_products', 250)
            ->assertJsonPath('data.entitlements.verified_badge', true)
            ->assertJsonPath('data.entitlements.analytics', true)
            ->assertJsonPath('data.usage.max_products', 250);
    }

    public function test_business_plan_limits_product_creation(): void
    {
        $seller = User::factory()->create();
        $this->vendor($seller);
        $plan = $this->plan([
            'price' => 0,
            'max_products' => 1,
            'verified_badge' => false,
            'analytics' => false,
            'broadcast_monthly_limit' => 0,
        ]);

        Sanctum::actingAs($seller);
        $this->postJson('/api/business/account/subscribe', [
            'business_plan_id' => $plan->id,
        ])->assertCreated();

        $payload = [
            'name' => 'Milk Tea',
            'price' => 2000,
            'stock_quantity' => 10,
        ];

        $this->postJson('/api/vendor/products', $payload)->assertCreated();

        $this->postJson('/api/vendor/products', ['name' => 'Green Tea'] + $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('product');
    }

    public function test_addons_grant_analytics_broadcasts_and_verified_badge(): void
    {
        $seller = User::factory()->create();
        $vendor = $this->vendor($seller);
        $free = $this->plan([
            'price' => 0,
            'max_products' => 25,
            'verified_badge' => false,
            'analytics' => false,
            'broadcast_monthly_limit' => 0,
        ]);
        $analytics = $this->addon(BusinessAddon::EFFECT_ANALYTICS, 1, ['price' => 3000]);
        $broadcasts = $this->addon(BusinessAddon::EFFECT_BROADCAST_MONTHLY_LIMIT, 10, ['price' => 4000]);
        $badge = $this->addon(BusinessAddon::EFFECT_VERIFIED_BADGE, 1, ['price' => 5000]);

        $this->fund($seller, 20000);
        Sanctum::actingAs($seller);

        $this->postJson('/api/business/account/subscribe', [
            'business_plan_id' => $free->id,
        ])->assertCreated();

        $this->getJson('/api/business/analytics')->assertForbidden();

        $this->postJson('/api/business/account/addons', [
            'business_addon_id' => $analytics->id,
        ])->assertCreated();

        $this->postJson('/api/business/account/addons', [
            'business_addon_id' => $broadcasts->id,
        ])->assertCreated();

        $this->postJson('/api/business/account/addons', [
            'business_addon_id' => $badge->id,
        ])->assertCreated();

        $this->getJson('/api/business/account')
            ->assertOk()
            ->assertJsonPath('data.entitlements.analytics', true)
            ->assertJsonPath('data.entitlements.broadcast_monthly_limit', 10)
            ->assertJsonPath('data.entitlements.verified_badge', true);

        $this->assertTrue($vendor->refresh()->is_verified);

        $this->getJson('/api/business/analytics')
            ->assertOk()
            ->assertJsonPath('data.period_days', 30);

        $this->getJson('/api/business/broadcasts')
            ->assertOk()
            ->assertJsonPath('usage.broadcast_monthly_limit', 10);
    }

    public function test_broadcast_reaches_customers_and_enforces_monthly_quota(): void
    {
        $seller = User::factory()->create();
        $vendor = $this->vendor($seller);
        $buyer = User::factory()->create();
        $this->orderFor($buyer, $vendor);

        $plan = $this->plan([
            'price' => 0,
            'broadcast_monthly_limit' => 1,
            'verified_badge' => false,
        ]);

        Sanctum::actingAs($seller);
        $this->postJson('/api/business/account/subscribe', [
            'business_plan_id' => $plan->id,
        ])->assertCreated();

        $this->postJson('/api/business/broadcasts', [
            'title' => 'Weekend promotion',
            'body' => 'Free delivery on every order this weekend.',
        ])
            ->assertCreated()
            ->assertJsonPath('audience_count', 1)
            ->assertJsonPath('sent_count', 1);

        $this->assertDatabaseHas('business_broadcasts', [
            'vendor_id' => $vendor->id,
            'audience_count' => 1,
            'sent_count' => 1,
        ]);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $buyer->id,
            'type' => 'business.broadcast',
        ]);

        $this->postJson('/api/business/broadcasts', [
            'title' => 'Another update',
            'body' => 'This should be rejected.',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('plan');
    }

    public function test_expired_plan_removes_verified_badge(): void
    {
        $seller = User::factory()->create();
        $vendor = $this->vendor($seller, ['is_verified' => true]);
        $plan = $this->plan();

        BusinessSubscription::query()->create([
            'user_id' => $seller->id,
            'vendor_id' => $vendor->id,
            'business_plan_id' => $plan->id,
            'status' => BusinessSubscription::STATUS_ACTIVE,
            'price_paid' => 15000,
            'currency' => 'ATT',
            'starts_at' => now()->subDays(40),
            'ends_at' => now()->subDay(),
        ]);

        BusinessAddonPurchase::query()->create([
            'user_id' => $seller->id,
            'vendor_id' => $vendor->id,
            'business_addon_id' => $this->addon(BusinessAddon::EFFECT_VERIFIED_BADGE, 1)->id,
            'status' => BusinessAddonPurchase::STATUS_ACTIVE,
            'price_paid' => 5000,
            'currency' => 'ATT',
            'starts_at' => now()->subDays(40),
            'ends_at' => now()->subDay(),
        ]);

        $this->artisan('business-accounts:expire')->assertSuccessful();

        $this->assertDatabaseHas('business_subscriptions', [
            'vendor_id' => $vendor->id,
            'status' => BusinessSubscription::STATUS_EXPIRED,
        ]);
        $this->assertDatabaseHas('business_addon_purchases', [
            'vendor_id' => $vendor->id,
            'status' => BusinessAddonPurchase::STATUS_EXPIRED,
        ]);
        $this->assertFalse($vendor->refresh()->is_verified);
    }

    public function test_business_directory_exposes_verified_badge(): void
    {
        $seller = User::factory()->create();
        $business = Business::query()->create([
            'name' => 'Golden Tea House',
            'slug' => 'golden-tea-house-'.uniqid(),
            'category' => Business::CATEGORY_CAFE,
            'is_active' => true,
        ]);

        $this->vendor($seller, ['is_verified' => true])
            ->businesses()
            ->attach($business->id);

        Sanctum::actingAs($seller);

        $response = $this->getJson('/api/businesses')->assertOk();
        $entry = collect($response->json('data'))->firstWhere('id', $business->id);

        $this->assertNotNull($entry);
        $this->assertTrue($entry['is_verified']);
    }

    public function test_switching_plans_replaces_the_previous_subscription(): void
    {
        $seller = User::factory()->create();
        $vendor = $this->vendor($seller);
        $first = $this->plan(['name' => 'Starter', 'price' => 0]);
        $second = $this->plan(['name' => 'Premium', 'price' => 10000]);

        $this->fund($seller, 10000);
        Sanctum::actingAs($seller);

        $this->postJson('/api/business/account/subscribe', [
            'business_plan_id' => $first->id,
        ])->assertCreated();

        $this->postJson('/api/business/account/subscribe', [
            'business_plan_id' => $second->id,
        ])->assertCreated();

        $this->assertSame(1, BusinessSubscription::query()
            ->where('vendor_id', $vendor->id)
            ->current()
            ->count());
        $this->assertSame(0, (int) Wallet::query()->where('user_id', $seller->id)->value('balance'));
    }
}
