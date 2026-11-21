<?php

namespace Tests\Feature;

use App\Modules\BusinessAccounts\Models\BusinessAddon;
use App\Modules\BusinessAccounts\Models\BusinessBroadcast;
use App\Modules\BusinessAccounts\Models\BusinessPlan;
use App\Modules\BusinessAccounts\Models\BusinessSubscription;
use App\Modules\BusinessAccounts\Services\BusinessBroadcastService;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\OrderItem;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BusinessAccountV2Test extends TestCase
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

    private function fund(User $user, int $amount): void
    {
        app(WalletService::class)->credit($user, $amount, WalletTransaction::REASON_TOPUP);
    }

    private function balance(User $user): int
    {
        return (int) Wallet::query()->where('user_id', $user->id)->value('balance');
    }

    private function orderFor(
        User $buyer,
        Vendor $vendor,
        int $amount = 2000,
        ?Carbon $createdAt = null,
        string $product = 'Milk Tea',
    ): Order {
        $createdAt ??= now();

        $order = Order::query()->create([
            'user_id' => $buyer->id,
            'number' => 'ORD-'.uniqid(),
            'status' => Order::STATUS_COMPLETED,
            'payment_status' => Order::PAYMENT_PAID,
            'subtotal' => $amount,
            'total' => $amount,
            'currency' => 'ATT',
            'placed_at' => $createdAt,
        ]);

        $order->forceFill([
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ])->save();

        OrderItem::query()->create([
            'order_id' => $order->id,
            'vendor_id' => $vendor->id,
            'name' => $product,
            'unit_price' => $amount,
            'quantity' => 1,
            'line_total' => $amount,
            'commission_amount' => (int) round($amount * 0.1),
            'vendor_amount' => $amount - (int) round($amount * 0.1),
            'payout_status' => OrderItem::PAYOUT_PENDING,
        ]);

        return $order;
    }

    public function test_auto_renew_extends_the_plan_before_expiry_and_records_a_payment(): void
    {
        $seller = User::factory()->create();
        $vendor = $this->vendor($seller);
        $plan = $this->plan(['price' => 10000]);

        $this->fund($seller, 20000);
        Sanctum::actingAs($seller);

        $this->postJson('/api/business/account/subscribe', [
            'business_plan_id' => $plan->id,
        ])->assertCreated()->assertJsonPath('auto_renew', true);

        $subscription = BusinessSubscription::query()->where('vendor_id', $vendor->id)->firstOrFail();
        $subscription->forceFill(['ends_at' => now()->addDays(2)])->save();

        $this->getJson('/api/business/account')
            ->assertOk()
            ->assertJsonPath('data.subscription.renewal_count', 0);

        $this->artisan('business-accounts:renew')->assertSuccessful();

        $subscription->refresh();

        $this->assertSame(1, (int) $subscription->renewal_count);
        $this->assertSame(0, (int) $subscription->renewal_failures);
        $this->assertTrue($subscription->ends_at->gt(now()->addDays(30)));
        $this->assertSame(0, $this->balance($seller));

        $payment = $subscription->payment;

        $this->assertNotNull($payment);
        $this->assertSame(10000, (int) $payment->amount);
        $this->assertSame('business_account_renewal', $payment->metadata['purpose'] ?? null);

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $seller->id,
            'type' => 'business.plan_renewed',
        ]);
    }

    public function test_failed_renewals_disable_auto_renew_after_the_configured_attempts(): void
    {
        config()->set('atutu.business_accounts.max_renewal_failures', 2);

        $seller = User::factory()->create();
        $vendor = $this->vendor($seller);
        $plan = $this->plan(['price' => 10000]);

        $subscription = BusinessSubscription::query()->create([
            'user_id' => $seller->id,
            'vendor_id' => $vendor->id,
            'business_plan_id' => $plan->id,
            'status' => BusinessSubscription::STATUS_ACTIVE,
            'price_paid' => 10000,
            'currency' => 'ATT',
            'auto_renew' => true,
            'starts_at' => now()->subDays(29),
            'ends_at' => now()->addDay(),
        ]);

        $this->artisan('business-accounts:renew')->assertSuccessful();
        $this->artisan('business-accounts:renew')->assertSuccessful();

        $subscription->refresh();

        $this->assertSame(2, (int) $subscription->renewal_failures);
        $this->assertFalse($subscription->auto_renew);
        $this->assertSame(2, (int) DB::table('user_notifications')
            ->where('user_id', $seller->id)
            ->where('type', 'business.plan_renewal_failed')
            ->count());
    }

    public function test_switching_plans_credits_unused_time_to_the_wallet(): void
    {
        $seller = User::factory()->create();
        $vendor = $this->vendor($seller);
        $starter = $this->plan(['name' => 'Starter', 'price' => 10000]);
        $premium = $this->plan(['name' => 'Premium', 'price' => 20000]);

        $this->fund($seller, 30000);
        Sanctum::actingAs($seller);

        $this->postJson('/api/business/account/subscribe', [
            'business_plan_id' => $starter->id,
        ])->assertCreated();

        $this->postJson('/api/business/account/subscribe', [
            'business_plan_id' => $premium->id,
        ])->assertCreated();

        $subscription = BusinessSubscription::query()
            ->where('vendor_id', $vendor->id)
            ->current()
            ->firstOrFail();

        $credit = (int) $subscription->proration_credit;

        $this->assertGreaterThan(9000, $credit);
        $this->assertSame($credit, $this->balance($seller));
        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $seller->id,
            'reason' => WalletTransaction::REASON_BUSINESS_PRORATION,
            'amount' => $credit,
        ]);

        $previous = BusinessSubscription::query()
            ->where('vendor_id', $vendor->id)
            ->where('id', '!=', $subscription->id)
            ->firstOrFail();

        $this->assertSame(BusinessSubscription::STATUS_CANCELLED, $previous->status);
    }

    public function test_expiry_reminders_fire_once_per_stage(): void
    {
        $seller = User::factory()->create();
        $vendor = $this->vendor($seller);
        $plan = $this->plan(['price' => 0]);

        $subscription = BusinessSubscription::query()->create([
            'user_id' => $seller->id,
            'vendor_id' => $vendor->id,
            'business_plan_id' => $plan->id,
            'status' => BusinessSubscription::STATUS_ACTIVE,
            'price_paid' => 0,
            'currency' => 'ATT',
            'auto_renew' => true,
            'starts_at' => now()->subDays(25),
            'ends_at' => now()->addDays(5),
        ]);

        $count = fn (): int => (int) DB::table('user_notifications')
            ->where('user_id', $seller->id)
            ->where('type', 'business.plan_expiring')
            ->count();

        $this->artisan('business-accounts:remind')->assertSuccessful();

        $this->assertSame(1, $count());
        $this->assertSame(1, (int) $subscription->refresh()->expiry_reminder_stage);

        $this->artisan('business-accounts:remind')->assertSuccessful();

        $this->assertSame(1, $count());

        $subscription->forceFill(['ends_at' => now()->addDays(2)])->save();

        $this->artisan('business-accounts:remind')->assertSuccessful();

        $this->assertSame(2, $count());
        $this->assertSame(2, (int) $subscription->refresh()->expiry_reminder_stage);
    }

    public function test_manual_renewal_extends_from_the_current_end_date(): void
    {
        $seller = User::factory()->create();
        $vendor = $this->vendor($seller);
        $plan = $this->plan(['price' => 5000, 'duration_days' => 30]);

        $this->fund($seller, 10000);
        Sanctum::actingAs($seller);

        $this->postJson('/api/business/account/subscribe', [
            'business_plan_id' => $plan->id,
        ])->assertCreated();

        $before = BusinessSubscription::query()->where('vendor_id', $vendor->id)->firstOrFail();

        $this->postJson('/api/business/account/renew')
            ->assertOk()
            ->assertJsonPath('renewal_count', 1)
            ->assertJsonPath('auto_renew', true);

        $after = $before->refresh();

        $this->assertSame(0, $this->balance($seller));
        $this->assertTrue($after->ends_at->gt($before->starts_at->copy()->addDays(59)));
    }

    public function test_payment_history_is_paginated_by_cursor(): void
    {
        $seller = User::factory()->create();
        $vendor = $this->vendor($seller);
        $plan = $this->plan(['price' => 4000]);
        $addon = BusinessAddon::query()->create([
            'name' => 'Extra analytics',
            'slug' => 'extra-analytics-'.uniqid(),
            'price' => 2000,
            'currency' => 'ATT',
            'duration_days' => 30,
            'effect_key' => BusinessAddon::EFFECT_ANALYTICS,
            'effect_value' => 1,
            'position' => 0,
            'is_active' => true,
        ]);

        $this->fund($seller, 10000);
        Sanctum::actingAs($seller);

        $this->postJson('/api/business/account/subscribe', ['business_plan_id' => $plan->id])->assertCreated();
        $this->postJson('/api/business/account/addons', ['business_addon_id' => $addon->id])->assertCreated();

        $this->getJson('/api/business/payments?limit=5')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.next_before_id', null);

        $first = $this->getJson('/api/business/payments?limit=1')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->assertNotNull($first->json('meta.next_before_id'));

        $second = $this->getJson('/api/business/payments?limit=1&before_id='.$first->json('meta.next_before_id'))
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->assertNotSame($first->json('data.0.id'), $second->json('data.0.id'));
        $this->assertContains($first->json('data.0.subject_type'), ['BusinessSubscription', 'BusinessAddonPurchase']);
    }

    public function test_scheduled_broadcasts_send_only_when_due(): void
    {
        $seller = User::factory()->create();
        $vendor = $this->vendor($seller);
        $buyer = User::factory()->create();
        $this->orderFor($buyer, $vendor);

        $plan = $this->plan([
            'price' => 0,
            'broadcast_monthly_limit' => 2,
            'verified_badge' => false,
        ]);

        Sanctum::actingAs($seller);
        $this->postJson('/api/business/account/subscribe', ['business_plan_id' => $plan->id])->assertCreated();

        $id = (int) $this->postJson('/api/business/broadcasts', [
            'title' => 'Weekend promotion',
            'body' => 'Free delivery this weekend.',
            'scheduled_for' => now()->addHour()->toIso8601String(),
        ])
            ->assertCreated()
            ->assertJsonPath('status', BusinessBroadcast::STATUS_SCHEDULED)
            ->assertJsonPath('sent_count', 0)
            ->json('id');

        $this->getJson('/api/business/broadcasts')
            ->assertOk()
            ->assertJsonPath('usage.broadcasts_scheduled', 1)
            ->assertJsonPath('usage.broadcasts_remaining', 1);

        $this->artisan('business-broadcasts:dispatch')->assertSuccessful();

        $this->assertDatabaseHas('business_broadcasts', [
            'id' => $id,
            'status' => BusinessBroadcast::STATUS_SCHEDULED,
        ]);

        BusinessBroadcast::query()->whereKey($id)->update(['scheduled_for' => now()->subMinute()]);

        $this->artisan('business-broadcasts:dispatch')->assertSuccessful();

        $this->assertDatabaseHas('business_broadcasts', [
            'id' => $id,
            'status' => BusinessBroadcast::STATUS_SENT,
            'sent_count' => 1,
        ]);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $buyer->id,
            'type' => 'business.broadcast',
        ]);
    }

    public function test_broadcast_drafts_segments_and_editing_respect_the_quota(): void
    {
        $seller = User::factory()->create();
        $vendor = $this->vendor($seller);
        $recent = User::factory()->create();
        $older = User::factory()->create();

        $this->orderFor($recent, $vendor);
        $this->orderFor($older, $vendor, 2000, now()->subDays(60));

        $plan = $this->plan([
            'price' => 0,
            'broadcast_monthly_limit' => 1,
            'verified_badge' => false,
        ]);

        Sanctum::actingAs($seller);
        $this->postJson('/api/business/account/subscribe', ['business_plan_id' => $plan->id])->assertCreated();

        $this->getJson('/api/business/broadcasts')
            ->assertOk()
            ->assertJsonPath('segments.0.count', 2)
            ->assertJsonPath('segments.1.count', 1)
            ->assertJsonPath('segments.2.count', 2);

        $id = (int) $this->postJson('/api/business/broadcasts', [
            'title' => 'Draft promotion',
            'body' => 'Draft body',
            'draft' => true,
        ])
            ->assertCreated()
            ->assertJsonPath('status', BusinessBroadcast::STATUS_DRAFT)
            ->assertJsonPath('audience', BusinessBroadcast::AUDIENCE_CUSTOMERS)
            ->assertJsonPath('audience_count', 2)
            ->assertJsonPath('is_editable', true)
            ->json('id');

        $this->getJson('/api/business/broadcasts')
            ->assertOk()
            ->assertJsonPath('usage.broadcasts_this_month', 0)
            ->assertJsonPath('usage.broadcasts_remaining', 1);

        $this->patchJson('/api/business/broadcasts/'.$id, [
            'title' => 'Recent buyers only',
            'audience' => BusinessBroadcast::AUDIENCE_RECENT_BUYERS,
        ])
            ->assertOk()
            ->assertJsonPath('audience_count', 1)
            ->assertJsonPath('status', BusinessBroadcast::STATUS_DRAFT);

        $this->postJson('/api/business/broadcasts/'.$id.'/send')
            ->assertOk()
            ->assertJsonPath('status', BusinessBroadcast::STATUS_SENT)
            ->assertJsonPath('sent_count', 1);

        $this->postJson('/api/business/broadcasts', [
            'title' => 'Over quota',
            'body' => 'Should be rejected.',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('plan');

        $cancelled = (int) $this->postJson('/api/business/broadcasts', [
            'title' => 'Cancelled draft',
            'body' => 'Never sent.',
            'draft' => true,
        ])->assertCreated()->json('id');

        $this->postJson('/api/business/broadcasts/'.$cancelled.'/cancel')
            ->assertOk()
            ->assertJsonPath('status', BusinessBroadcast::STATUS_CANCELLED);
    }

    public function test_analytics_supports_ranges_daily_series_and_csv_export(): void
    {
        $seller = User::factory()->create();
        $vendor = $this->vendor($seller);
        $repeat = User::factory()->create(['name' => 'Repeat Buyer']);
        $old = User::factory()->create(['name' => 'Old Buyer']);

        $plan = $this->plan(['price' => 0, 'analytics' => true]);

        Sanctum::actingAs($seller);
        $this->postJson('/api/business/account/subscribe', ['business_plan_id' => $plan->id])->assertCreated();

        $this->orderFor($repeat, $vendor, 2000, now()->subDays(3));
        $this->orderFor($repeat, $vendor, 3000, now(), 'Green Tea');
        $this->orderFor($old, $vendor, 2000, now()->subDays(10));

        $this->getJson('/api/business/analytics?days=7')
            ->assertOk()
            ->assertJsonPath('data.period_days', 7)
            ->assertJsonCount(7, 'data.daily')
            ->assertJsonPath('data.orders_count', 2)
            ->assertJsonPath('data.gross_sales', 5000)
            ->assertJsonPath('data.customers_count', 1)
            ->assertJsonPath('data.repeat_customers', 1)
            ->assertJsonPath('data.top_customers.0.revenue', 5000)
            ->assertJsonPath('data.top_products.0.name', 'Green Tea');

        $this->getJson('/api/business/analytics?from='.now()->subDays(10)->toDateString().'&to='.now()->toDateString())
            ->assertOk()
            ->assertJsonPath('data.period_days', 11)
            ->assertJsonCount(11, 'data.daily')
            ->assertJsonPath('data.orders_count', 3)
            ->assertJsonPath('data.gross_sales', 7000)
            ->assertJsonPath('data.customers_count', 2);

        $csv = $this->get('/api/business/analytics/export?days=7')
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');

        $this->assertStringContainsString('Date,Orders', $csv->streamedContent());
        $this->assertStringContainsString('Total,2,5000,2', $csv->streamedContent());
        $this->assertStringContainsString('Top customers', $csv->streamedContent());
    }

    public function test_broadcast_service_excludes_the_owner_from_recipients(): void
    {
        $seller = User::factory()->create();
        $vendor = $this->vendor($seller);
        $buyer = User::factory()->create();

        $this->orderFor($seller, $vendor);
        $this->orderFor($buyer, $vendor);

        $service = app(BusinessBroadcastService::class);

        $this->assertSame([$buyer->id], $service->recipientIds($vendor, BusinessBroadcast::AUDIENCE_CUSTOMERS, $seller->id)->all());
        $this->assertSame(2, $service->segments($vendor)[0]['count']);
    }
}
