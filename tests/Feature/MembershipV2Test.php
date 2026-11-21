<?php

namespace Tests\Feature;

use App\Modules\Memberships\Models\LoyaltyAccount;
use App\Modules\Memberships\Models\LoyaltyTransaction;
use App\Modules\Memberships\Models\MembershipPlan;
use App\Modules\Memberships\Models\MembershipSubscription;
use App\Modules\Memberships\Services\LoyaltyService;
use App\Modules\Memberships\Services\MembershipService;
use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MembershipV2Test extends TestCase
{
    use RefreshDatabase;

    private function plan(array $attributes = []): MembershipPlan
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
            'free_shipping' => false,
            'points_multiplier' => 2,
            'position' => 0,
            'is_active' => true,
            'is_featured' => false,
        ], $attributes));
    }

    private function fundWallet(User $user, int $amount): void
    {
        Wallet::query()->updateOrCreate(
            ['user_id' => $user->id],
            ['balance' => $amount, 'currency' => 'ATT'],
        );
    }

    private function subscription(User $user, MembershipPlan $plan, array $attributes = []): MembershipSubscription
    {
        return MembershipSubscription::query()->create(array_merge([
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
        ], $attributes));
    }

    public function test_plan_discount_rules_respect_minimum_spend_and_cap(): void
    {
        $plan = $this->plan([
            'discount_percent' => 20,
            'min_spend_for_discount' => 5000,
            'max_discount_amount' => 1500,
        ]);

        $this->assertSame(0, $plan->discountAmountFor(4000));
        $this->assertSame(1000, $plan->discountAmountFor(5000));
        $this->assertSame(1500, $plan->discountAmountFor(20000));

        $uncapped = $this->plan(['discount_percent' => 20, 'max_discount_amount' => null]);

        $this->assertSame(2000, $uncapped->discountAmountFor(10000));
    }

    public function test_plans_api_exposes_pricing_rule_fields(): void
    {
        $user = User::factory()->create();
        $plan = $this->plan([
            'trial_days' => 5,
            'min_spend_for_discount' => 2000,
            'max_discount_amount' => 900,
            'tier_level' => 3,
            'is_featured' => true,
        ]);

        Sanctum::actingAs($user);

        $this->getJson('/api/membership/plans')
            ->assertOk()
            ->assertJsonPath('data.0.id', $plan->id)
            ->assertJsonPath('data.0.trial_days', 5)
            ->assertJsonPath('data.0.has_trial', true)
            ->assertJsonPath('data.0.min_spend_for_discount', 2000)
            ->assertJsonPath('data.0.max_discount_amount', 900)
            ->assertJsonPath('data.0.tier_level', 3)
            ->assertJsonPath('data.0.is_featured', true);
    }

    public function test_trial_days_are_granted_once_and_extend_the_paid_period(): void
    {
        $user = User::factory()->create();
        $plan = $this->plan(['trial_days' => 7]);
        $second = $this->plan(['name' => 'Atutu Elite', 'trial_days' => 7]);

        $this->fundWallet($user, 20000);
        Sanctum::actingAs($user);

        $this->postJson('/api/membership/subscribe', [
            'membership_plan_id' => $plan->id,
            'auto_renew' => false,
        ])->assertCreated()
            ->assertJsonPath('is_trial', true)
            ->assertJsonPath('auto_renew', false);

        $first = MembershipSubscription::query()->where('user_id', $user->id)->sole();

        $this->assertTrue($first->trial_ends_at->between(now()->addDays(6), now()->addDays(8)));
        $this->assertTrue($first->ends_at->between(now()->addDays(36), now()->addDays(38)));

        $this->postJson('/api/membership/subscribe', [
            'membership_plan_id' => $second->id,
            'auto_renew' => true,
        ])->assertCreated()
            ->assertJsonPath('is_trial', false)
            ->assertJsonPath('auto_renew', true);
    }

    public function test_an_active_plan_cannot_be_bought_again_with_another_billing_cycle(): void
    {
        $user = User::factory()->create();
        $plan = $this->plan(['price' => 5000]);

        $this->fundWallet($user, 100000);
        Sanctum::actingAs($user);

        $this->postJson('/api/membership/subscribe', [
            'membership_plan_id' => $plan->id,
            'billing_cycle' => 'monthly',
        ])->assertCreated();

        $this->postJson('/api/membership/subscribe', [
            'membership_plan_id' => $plan->id,
            'billing_cycle' => 'yearly',
        ])->assertStatus(422)
            ->assertJsonValidationErrors('membership_plan_id');

        $this->assertSame(
            1,
            MembershipSubscription::query()
                ->where('user_id', $user->id)
                ->where('status', MembershipSubscription::STATUS_ACTIVE)
                ->count(),
        );
        $this->assertSame(95000, (int) Wallet::query()->where('user_id', $user->id)->value('balance'));
    }

    public function test_the_plan_can_be_bought_again_once_it_has_expired(): void
    {
        $user = User::factory()->create();
        $plan = $this->plan(['price' => 5000, 'yearly_discount_percent' => 17]);

        $lapsed = $this->subscription($user, $plan, [
            'billing_cycle' => MembershipPlan::CYCLE_MONTHLY,
            'price_paid' => 5000,
            'ends_at' => now()->subDay(),
        ]);

        $this->fundWallet($user, 100000);
        Sanctum::actingAs($user);

        $this->postJson('/api/membership/subscribe', [
            'membership_plan_id' => $plan->id,
            'billing_cycle' => 'yearly',
            'auto_renew' => false,
        ])->assertCreated()
            ->assertJsonPath('billing_cycle', 'yearly')
            ->assertJsonPath('status', MembershipSubscription::STATUS_ACTIVE);

        $this->assertSame(MembershipSubscription::STATUS_EXPIRED, $lapsed->refresh()->status);

        $renewed = MembershipSubscription::query()->where('user_id', $user->id)->orderByDesc('id')->firstOrFail();

        $this->assertSame(MembershipPlan::CYCLE_YEARLY, $renewed->billing_cycle);
        $this->assertSame($plan->yearlyPrice(), (int) $renewed->price_paid);
        $this->assertTrue($renewed->ends_at->between(now()->addDays(364), now()->addDays(366)));
        $this->assertSame(100000 - $plan->yearlyPrice(), (int) Wallet::query()->where('user_id', $user->id)->value('balance'));
    }

    public function test_the_plan_can_be_bought_again_once_the_paid_period_ends_even_in_grace(): void
    {
        $user = User::factory()->create();
        $plan = $this->plan(['price' => 5000]);

        $inGrace = $this->subscription($user, $plan, [
            'price_paid' => 5000,
            'ends_at' => now()->subHour(),
            'grace_ends_at' => now()->addDays(2),
        ]);

        $this->fundWallet($user, 100000);
        Sanctum::actingAs($user);

        $this->postJson('/api/membership/subscribe', [
            'membership_plan_id' => $plan->id,
            'billing_cycle' => 'monthly',
        ])->assertCreated();

        $this->assertSame(MembershipSubscription::STATUS_CANCELLED, $inGrace->refresh()->status);
        $this->assertSame(
            1,
            MembershipSubscription::query()
                ->where('user_id', $user->id)
                ->where('status', MembershipSubscription::STATUS_ACTIVE)
                ->count(),
        );
    }

    public function test_switching_plans_credits_unused_time_to_the_wallet(): void
    {
        $user = User::factory()->create();
        $plan = $this->plan(['price' => 3000]);
        $upgrade = $this->plan(['name' => 'Atutu Elite', 'price' => 5000]);

        $this->fundWallet($user, 20000);
        Sanctum::actingAs($user);

        $this->postJson('/api/membership/subscribe', [
            'membership_plan_id' => $plan->id,
        ])->assertCreated();

        $this->postJson('/api/membership/subscribe', [
            'membership_plan_id' => $upgrade->id,
        ])->assertCreated();

        $subscription = MembershipSubscription::query()
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->firstOrFail();

        $this->assertSame($plan->id, (int) $subscription->switched_from_plan_id);
        $this->assertGreaterThan(2900, (int) $subscription->proration_credit);
        $this->assertLessThanOrEqual(3000, (int) $subscription->proration_credit);

        $expected = 20000 - 3000 + (int) $subscription->proration_credit - 5000;
        $this->assertSame($expected, (int) Wallet::query()->where('user_id', $user->id)->value('balance'));

        $this->assertSame(
            1,
            MembershipSubscription::query()->where('user_id', $user->id)->where('status', MembershipSubscription::STATUS_CANCELLED)->count(),
        );
    }

    public function test_auto_renew_and_failed_renewals_enter_grace(): void
    {
        $funded = User::factory()->create();
        $broke = User::factory()->create();
        $plan = $this->plan(['price' => 3000]);

        $fundedSub = $this->subscription($funded, $plan, [
            'ends_at' => now()->addDay(),
            'auto_renew' => true,
        ]);

        $brokeSub = $this->subscription($broke, $plan, [
            'ends_at' => now()->addDay(),
            'auto_renew' => true,
        ]);

        $this->fundWallet($funded, 10000);

        $this->artisan('memberships:renew')->assertSuccessful();

        $fundedSub->refresh();
        $brokeSub->refresh();

        $this->assertSame(1, (int) $fundedSub->renewal_count);
        $this->assertTrue($fundedSub->ends_at->greaterThan(now()->addDays(25)));
        $this->assertSame(7000, (int) Wallet::query()->where('user_id', $funded->id)->value('balance'));

        $this->assertSame(1, (int) $brokeSub->renewal_failures);
        $this->assertNotNull($brokeSub->grace_ends_at);
        $this->assertTrue($brokeSub->auto_renew);

        $brokeSub->forceFill(['ends_at' => now()->subHour()])->save();

        $this->assertTrue($brokeSub->refresh()->isCurrent());
        $this->assertTrue(MembershipSubscription::query()->current()->whereKey($brokeSub->id)->exists());

        // Grace keeps the membership alive until the grace window closes.
        $this->artisan('memberships:expire')->assertSuccessful();
        $this->assertSame(MembershipSubscription::STATUS_ACTIVE, $brokeSub->refresh()->status);

        $brokeSub->forceFill(['grace_ends_at' => now()->subHour()])->save();

        $this->artisan('memberships:expire')->assertSuccessful();
        $this->assertSame(MembershipSubscription::STATUS_EXPIRED, $brokeSub->refresh()->status);
    }

    public function test_expiry_reminders_are_sent_once_per_stage(): void
    {
        $user = User::factory()->create();
        $plan = $this->plan();
        $subscription = $this->subscription($user, $plan, ['ends_at' => now()->addDays(6)]);

        $this->artisan('memberships:remind')->assertSuccessful();

        $this->assertSame(1, UserNotification::query()
            ->where('user_id', $user->id)
            ->where('type', 'membership.expiring')
            ->count());

        $this->assertSame(1, (int) $subscription->refresh()->expiry_reminder_stage);

        $this->artisan('memberships:remind')->assertSuccessful();

        $this->assertSame(1, UserNotification::query()
            ->where('user_id', $user->id)
            ->where('type', 'membership.expiring')
            ->count());

        $subscription->forceFill(['ends_at' => now()->addDays(2)])->save();

        $this->artisan('memberships:remind')->assertSuccessful();

        $this->assertSame(2, UserNotification::query()
            ->where('user_id', $user->id)
            ->where('type', 'membership.expiring')
            ->count());

        $this->assertSame(2, (int) $subscription->refresh()->expiry_reminder_stage);
    }

    public function test_admin_can_toggle_duplicate_move_and_bulk_update_plans(): void
    {
        $admin = User::factory()->admin()->create();
        $first = $this->plan(['name' => 'Starter', 'position' => 0]);
        $second = $this->plan(['name' => 'Pro', 'position' => 5]);

        $this->actingAs($admin);

        $this->post(route('admin.memberships.toggle', $first))->assertRedirect();
        $this->assertFalse($first->refresh()->is_active);

        $this->post(route('admin.memberships.duplicate', $first))->assertRedirect();
        $copy = MembershipPlan::query()->where('name', 'Starter (copy)')->sole();
        $this->assertFalse($copy->is_active);
        $this->assertNotSame($first->slug, $copy->slug);

        $this->post(route('admin.memberships.move', $first), ['direction' => 'down'])->assertRedirect();
        $this->assertSame(0, (int) $second->refresh()->position);
        $this->assertSame(1, (int) $first->refresh()->position);

        $this->post(route('admin.memberships.bulk'), [
            'action' => 'activate',
            'ids' => [$first->id, $second->id, $copy->id],
        ])->assertRedirect();

        $this->assertSame(3, MembershipPlan::query()->where('is_active', true)->count());
    }

    public function test_admin_can_grant_extend_and_auto_renew_subscriptions(): void
    {
        $admin = User::factory()->admin()->create();
        $customer = User::factory()->create();
        $plan = $this->plan();

        $this->actingAs($admin);

        $this->post(route('admin.memberships.subscriptions.grant'), [
            'user_id' => $customer->id,
            'membership_plan_id' => $plan->id,
            'billing_cycle' => 'monthly',
            'days' => 10,
        ])->assertRedirect();

        $subscription = MembershipSubscription::query()->where('user_id', $customer->id)->sole();

        $this->assertTrue($subscription->is_comped);
        $this->assertSame(0, (int) $subscription->price_paid);
        $this->assertSame($admin->id, (int) $subscription->granted_by_id);
        $this->assertTrue($subscription->ends_at->between(now()->addDays(9), now()->addDays(11)));

        $this->post(route('admin.memberships.subscriptions.extend', $subscription), ['days' => 5])
            ->assertRedirect();

        $this->assertTrue($subscription->refresh()->ends_at->between(now()->addDays(14), now()->addDays(16)));

        $this->post(route('admin.memberships.subscriptions.auto_renew', $subscription))->assertRedirect();
        $this->assertTrue($subscription->refresh()->auto_renew);
    }

    public function test_admin_refund_credits_wallet_and_reverses_loyalty(): void
    {
        $admin = User::factory()->admin()->create();
        $customer = User::factory()->create();
        $plan = $this->plan(['price' => 4000]);

        $subscription = $this->subscription($customer, $plan, ['price_paid' => 4000]);

        app(LoyaltyService::class)->awardSpend(
            $customer,
            4000,
            LoyaltyTransaction::SOURCE_MEMBERSHIP,
            (int) $subscription->id,
            'Membership',
            null,
            false,
        );

        $this->assertSame(4, (int) LoyaltyAccount::query()->where('user_id', $customer->id)->value('points_balance'));

        $this->actingAs($admin);

        $this->post(route('admin.memberships.subscriptions.refund', $subscription), [
            'reason' => 'Customer changed their mind',
        ])->assertRedirect();

        $subscription->refresh();

        $this->assertNotNull($subscription->refunded_at);
        $this->assertSame($admin->id, (int) $subscription->refunded_by_id);
        $this->assertSame(MembershipSubscription::STATUS_CANCELLED, $subscription->status);
        $this->assertSame(4000, (int) Wallet::query()->where('user_id', $customer->id)->value('balance'));
        $this->assertSame(0, (int) LoyaltyAccount::query()->where('user_id', $customer->id)->value('points_balance'));

        $this->post(route('admin.memberships.subscriptions.refund', $subscription), [
            'reason' => 'Duplicate',
        ])->assertRedirect()
            ->assertSessionHasErrors('subscription');
    }

    public function test_admin_can_force_expire_and_cancel_subscriptions(): void
    {
        $admin = User::factory()->admin()->create();
        $customer = User::factory()->create();
        $plan = $this->plan();

        $expiring = $this->subscription($customer, $plan);
        $cancelling = $this->subscription(User::factory()->create(), $plan);

        $this->actingAs($admin);

        $this->post(route('admin.memberships.subscriptions.force_expire', $expiring))->assertRedirect();

        $expiring->refresh();
        $this->assertSame(MembershipSubscription::STATUS_EXPIRED, $expiring->status);
        $this->assertFalse($expiring->auto_renew);

        $this->post(route('admin.memberships.subscriptions.cancel', $cancelling))->assertRedirect();

        $this->assertNotNull($cancelling->refresh()->cancelled_at);
    }

    public function test_service_can_toggle_auto_renew_for_the_current_member(): void
    {
        $user = User::factory()->create();
        $plan = $this->plan(['price' => 2000]);
        $subscription = $this->subscription($user, $plan);

        $this->fundWallet($user, 5000);

        $service = app(MembershipService::class);

        $updated = $service->updateAutoRenew($user, true);
        $this->assertTrue($updated->auto_renew);

        $service->setAutoRenew($updated, false);
        $this->assertFalse($subscription->refresh()->auto_renew);
        $this->assertNotNull($subscription->cancelled_at);
    }
}
