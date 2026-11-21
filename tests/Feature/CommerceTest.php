<?php

namespace Tests\Feature;

use App\Modules\Memberships\Models\LoyaltyAccount;
use App\Modules\Memberships\Models\LoyaltyTransaction;
use App\Modules\Memberships\Models\MembershipPlan;
use App\Modules\Memberships\Models\MembershipSubscription;
use App\Modules\Memberships\Services\LoyaltyService;
use App\Modules\Shop\Models\Coupon;
use App\Modules\Shop\Models\CouponRedemption;
use App\Modules\Shop\Models\Discount;
use App\Modules\Shop\Models\Product;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CommerceTest extends TestCase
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

    private function fundWallet(User $user, int $amount): void
    {
        Sanctum::actingAs($user);

        $methodId = (int) $this->postJson('/api/payment-methods', [
            'type' => 'card',
            'card_number' => '4242424242424242',
            'exp_month' => 12,
            'exp_year' => now()->year + 2,
            'cvv' => '123',
        ])->assertCreated()->json('id');

        $this->postJson('/api/wallet/topups', [
            'amount' => $amount,
            'payment_method_id' => $methodId,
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

    private function plan(array $attributes = []): MembershipPlan
    {
        return MembershipPlan::query()->create(array_merge([
            'name' => 'Atutu Pro',
            'slug' => 'atutu-pro-'.uniqid(),
            'price' => 3000,
            'currency' => 'ATT',
            'duration_days' => 30,
            'discount_percent' => 10,
            'free_shipping' => true,
            'points_multiplier' => 2,
            'perks' => ['10% off', 'Free delivery'],
            'position' => 0,
            'is_active' => true,
        ], $attributes));
    }

    private function coupon(array $attributes = []): Coupon
    {
        return Coupon::query()->create(array_merge([
            'code' => 'SAVE20',
            'name' => 'Save 20%',
            'type' => Coupon::TYPE_PERCENT,
            'value' => 20,
            'min_subtotal' => 2000,
            'max_discount' => 1000,
            'per_user_limit' => 1,
            'applies_to' => Coupon::APPLIES_ALL,
            'is_active' => true,
        ], $attributes));
    }

    public function test_automatic_discounts_apply_to_quotes_and_orders(): void
    {
        $user = User::factory()->create();
        $product = $this->product();

        Discount::query()->create([
            'name' => 'Weekend sale',
            'type' => Discount::TYPE_PERCENT,
            'value' => 10,
            'min_subtotal' => 1000,
            'applies_to' => Discount::APPLIES_ALL,
            'priority' => 10,
            'is_active' => true,
        ]);

        $this->fundWallet($user, 10000);

        Sanctum::actingAs($user);
        $this->postJson('/api/shop/cart', ['product_id' => $product->id, 'quantity' => 3])->assertOk();

        $quote = $this->postJson('/api/shop/checkout/quote')
            ->assertOk()
            ->json('data');

        $this->assertSame(6000, $quote['subtotal']);
        $this->assertSame(600, $quote['discount_total']);
        $this->assertSame(5400, $quote['total']);
        $this->assertSame(5, $quote['points_earned']);

        $order = $this->postJson('/api/orders', [
            'shipping_address' => $this->shipping(),
            'use_wallet' => true,
        ])->assertCreated()
            ->assertJsonPath('discount_total', 600)
            ->assertJsonPath('total', 5400)
            ->assertJsonPath('points_earned', 5)
            ->json();

        $this->assertNotEmpty($order['discounts']);
        $this->assertSame(5, (int) LoyaltyAccount::query()->where('user_id', $user->id)->value('points_balance'));
    }

    public function test_a_coupon_is_applied_once_and_restored_when_the_order_is_cancelled(): void
    {
        $user = User::factory()->create();
        $product = $this->product();
        $coupon = $this->coupon();

        $this->fundWallet($user, 10000);

        Sanctum::actingAs($user);
        $this->postJson('/api/shop/cart', ['product_id' => $product->id, 'quantity' => 3])->assertOk();

        $this->getJson('/api/shop/coupons')
            ->assertOk()
            ->assertJsonPath('data.0.code', 'SAVE20');

        $quote = $this->postJson('/api/shop/checkout/quote', ['coupon_code' => 'SAVE20'])
            ->assertOk()
            ->json('data');

        $this->assertSame(1000, $quote['coupon_discount']);
        $this->assertSame('SAVE20', $quote['coupon']['code']);
        $this->assertSame(5000, $quote['total']);

        $orderId = $this->postJson('/api/orders', [
            'shipping_address' => $this->shipping(),
            'use_wallet' => true,
            'coupon_code' => 'SAVE20',
        ])->assertCreated()
            ->assertJsonPath('coupon_code', 'SAVE20')
            ->assertJsonPath('coupon_discount', 1000)
            ->assertJsonPath('total', 5000)
            ->json('id');

        $this->assertSame(1, $coupon->refresh()->used_count);
        $this->assertSame(1, CouponRedemption::query()->where('order_id', $orderId)->count());

        $this->postJson('/api/shop/cart', ['product_id' => $product->id, 'quantity' => 1])->assertOk();

        $this->postJson('/api/shop/checkout/quote', ['coupon_code' => 'SAVE20'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('coupon_code');

        $this->postJson('/api/orders/'.$orderId.'/cancel')->assertOk();

        $this->assertSame(0, $coupon->refresh()->used_count);
        $this->assertSame(0, CouponRedemption::query()->where('order_id', $orderId)->count());
        $this->assertSame(10000, Wallet::query()->where('user_id', $user->id)->value('balance'));
        $this->assertSame(0, (int) LoyaltyAccount::query()->where('user_id', $user->id)->value('points_balance'));
    }

    public function test_membership_subscription_adds_discounts_and_free_shipping(): void
    {
        config(['atutu.shop.shipping_fee' => 500]);

        $user = User::factory()->create();
        $product = $this->product();
        $plan = $this->plan();

        $this->fundWallet($user, 10000);

        Sanctum::actingAs($user);

        $this->getJson('/api/membership/plans')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Atutu Pro');

        $this->postJson('/api/membership/subscribe', [
            'membership_plan_id' => $plan->id,
            'use_wallet' => true,
        ])->assertCreated()
            ->assertJsonPath('status', MembershipSubscription::STATUS_ACTIVE)
            ->assertJsonPath('plan.name', 'Atutu Pro');

        $this->assertSame(7000, Wallet::query()->where('user_id', $user->id)->value('balance'));

        $this->getJson('/api/membership')
            ->assertOk()
            ->assertJsonPath('data.subscription.plan.id', $plan->id)
            ->assertJsonPath('data.subscription.is_active', true);

        $this->postJson('/api/shop/cart', ['product_id' => $product->id, 'quantity' => 3])->assertOk();

        $quote = $this->postJson('/api/shop/checkout/quote')
            ->assertOk()
            ->json('data');

        $this->assertSame(600, $quote['membership_discount']);
        $this->assertTrue($quote['free_shipping']);
        $this->assertSame(0, $quote['shipping_fee']);
        $this->assertSame(5400, $quote['total']);
        $this->assertSame(10, $quote['points_earned']);

        $this->postJson('/api/orders', [
            'shipping_address' => $this->shipping(),
            'use_wallet' => true,
        ])->assertCreated()->assertJsonPath('total', 5400);

        $this->postJson('/api/membership/cancel')
            ->assertOk()
            ->assertJsonPath('is_active', true)
            ->assertJsonPath('status', MembershipSubscription::STATUS_ACTIVE);

        $this->assertNotNull(MembershipSubscription::query()->where('user_id', $user->id)->value('cancelled_at'));
    }

    public function test_yearly_membership_applies_discount_and_marks_premium(): void
    {
        $user = User::factory()->create();
        $plan = $this->plan(['price' => 5000, 'yearly_discount_percent' => 17]);

        $this->fundWallet($user, 60000);

        Sanctum::actingAs($user);

        $this->getJson('/api/membership/plans')
            ->assertOk()
            ->assertJsonPath('data.0.monthly_price', 5000)
            ->assertJsonPath('data.0.yearly_price', 49800)
            ->assertJsonPath('data.0.yearly_base_price', 60000)
            ->assertJsonPath('data.0.yearly_discount_percent', 17)
            ->assertJsonPath('data.0.yearly_savings', 10200)
            ->assertJsonPath('data.0.yearly_free_months', 2)
            ->assertJsonPath('data.0.yearly_effective_monthly_price', 4150)
            ->assertJsonPath('data.0.billing_cycles.1.cycle', 'yearly');

        $this->postJson('/api/membership/subscribe', [
            'membership_plan_id' => $plan->id,
            'billing_cycle' => 'yearly',
            'use_wallet' => true,
        ])->assertCreated()
            ->assertJsonPath('billing_cycle', 'yearly')
            ->assertJsonPath('is_yearly', true)
            ->assertJsonPath('period_days', 365)
            ->assertJsonPath('base_price', 60000)
            ->assertJsonPath('discount_amount', 10200)
            ->assertJsonPath('price_paid', 49800);

        $this->assertSame(10200, Wallet::query()->where('user_id', $user->id)->value('balance'));

        $subscription = MembershipSubscription::query()->where('user_id', $user->id)->sole();

        $this->assertSame('yearly', $subscription->billing_cycle);
        $this->assertTrue($subscription->ends_at->greaterThan(now()->addDays(364)));

        $this->getJson('/api/membership')
            ->assertOk()
            ->assertJsonPath('data.is_premium', true)
            ->assertJsonPath('data.subscription.billing_cycle', 'yearly');

        $this->postJson('/api/membership/subscribe', [
            'membership_plan_id' => $plan->id,
            'billing_cycle' => 'yearly',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('membership_plan_id');

        $this->postJson('/api/membership/subscribe', [
            'membership_plan_id' => $plan->id,
            'billing_cycle' => 'weekly',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('billing_cycle');
    }

    public function test_points_can_be_redeemed_and_are_returned_on_cancellation(): void
    {
        $user = User::factory()->create();
        $product = $this->product();

        app(LoyaltyService::class)->adjust($user, 2000, 'Test grant');

        $this->fundWallet($user, 10000);

        Sanctum::actingAs($user);
        $this->postJson('/api/shop/cart', ['product_id' => $product->id, 'quantity' => 3])->assertOk();

        $quote = $this->postJson('/api/shop/checkout/quote', ['points_redeemed' => 1000])
            ->assertOk()
            ->json('data');

        $this->assertSame(1000, $quote['points_redeemed']);
        $this->assertSame(1000, $quote['points_discount']);
        $this->assertSame(5000, $quote['total']);
        $this->assertSame(2000, $quote['points_balance']);

        $orderId = $this->postJson('/api/orders', [
            'shipping_address' => $this->shipping(),
            'use_wallet' => true,
            'points_redeemed' => 1000,
        ])->assertCreated()
            ->assertJsonPath('points_redeemed', 1000)
            ->assertJsonPath('points_discount', 1000)
            ->assertJsonPath('total', 5000)
            ->json('id');

        $this->assertSame(1005, (int) LoyaltyAccount::query()->where('user_id', $user->id)->value('points_balance'));

        $this->getJson('/api/loyalty')
            ->assertOk()
            ->assertJsonPath('data.points_balance', 1005)
            ->assertJsonPath('data.transactions.0.reason', LoyaltyTransaction::REASON_EARNED);

        $this->postJson('/api/orders/'.$orderId.'/cancel')->assertOk();

        $this->assertSame(2000, (int) LoyaltyAccount::query()->where('user_id', $user->id)->value('points_balance'));
        $this->assertTrue(
            LoyaltyTransaction::query()
                ->where('order_id', $orderId)
                ->where('reason', LoyaltyTransaction::REASON_REFUNDED)
                ->exists(),
        );
    }

    public function test_invalid_coupons_and_excess_points_are_rejected(): void
    {
        $user = User::factory()->create();
        $product = $this->product();

        Sanctum::actingAs($user);
        $this->postJson('/api/shop/cart', ['product_id' => $product->id, 'quantity' => 1])->assertOk();

        $this->postJson('/api/shop/checkout/quote', ['coupon_code' => 'MISSING'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('coupon_code');

        $this->postJson('/api/shop/checkout/quote', ['points_redeemed' => 500])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('points_redeemed');

        $this->postJson('/api/orders', [
            'shipping_address' => $this->shipping(),
            'coupon_code' => 'MISSING',
        ])->assertUnprocessable();
    }

    public function test_overdue_memberships_are_marked_expired(): void
    {
        $user = User::factory()->create();
        $plan = $this->plan();

        $subscription = MembershipSubscription::query()->create([
            'user_id' => $user->id,
            'membership_plan_id' => $plan->id,
            'status' => MembershipSubscription::STATUS_ACTIVE,
            'price_paid' => $plan->price,
            'currency' => $plan->currency,
            'starts_at' => now()->subMonth(),
            'ends_at' => now()->subDay(),
        ]);

        $this->artisan('memberships:expire')->assertSuccessful();

        $this->assertSame(
            MembershipSubscription::STATUS_EXPIRED,
            $subscription->refresh()->status,
        );
    }
}
