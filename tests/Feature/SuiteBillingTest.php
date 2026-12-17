<?php

namespace Tests\Feature;

use App\Modules\Subscriptions\Models\SuiteBillingInvoice;
use App\Modules\Subscriptions\Models\SuitePlan;
use App\Modules\Subscriptions\Models\SuitePlanFeature;
use App\Modules\Subscriptions\Models\SuiteSubscription;
use App\Modules\Subscriptions\Services\SuiteSubscriptionService;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\SuiteApps;
use App\Modules\Suite\Support\SuiteAvailability;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The suite is a paid product: an app opens when a plan pays for it and closes when
 * the money stops. Buying goes through the wallet like every other platform fee, and
 * the licence is the row that payment writes — never a client flag.
 */
class SuiteBillingTest extends TestCase
{
    use RefreshDatabase;

    private SuiteWorkspace $workspace;

    private User $owner;

    private SuitePlan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        config(['atutu.suite.require_paid_plan' => true]);

        $this->owner = User::factory()->create();

        $this->workspace = SuiteWorkspace::query()->create([
            'name' => 'Trader', 'slug' => 'trader', 'status' => 'active', 'owner_id' => $this->owner->id,
        ]);

        SuiteMember::query()->create([
            'workspace_id' => $this->workspace->id,
            'user_id' => $this->owner->id,
            'role' => SuiteMember::ROLE_OWNER,
            'status' => SuiteMember::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);

        $this->plan = SuitePlan::query()->create([
            'name' => 'Business Suite', 'slug' => 'suite-business', 'description' => 'Books and CRM.',
            'price' => 45000, 'currency' => 'MMK', 'billing_period' => SuitePlan::PERIOD_MONTHLY,
            'seat_limit' => 25, 'is_public' => true, 'is_active' => true,
        ]);

        foreach ([SuiteApps::BOOKS, SuiteApps::CRM] as $app) {
            SuitePlanFeature::query()->create([
                'plan_id' => $this->plan->id, 'app' => $app, 'key' => 'included',
                'value' => 'true', 'value_numeric' => 1,
            ]);
        }

        Sanctum::actingAs($this->owner);
    }

    public function test_nothing_opens_before_a_plan_is_bought(): void
    {
        $apps = collect($this->getJson('/api/v1/suite')->assertOk()->json('data.apps'));

        $this->assertFalse($apps->firstWhere('key', SuiteApps::BOOKS)['open']);
        $this->assertSame(SuiteAvailability::LOCKED_UNSUBSCRIBED, $apps->firstWhere('key', SuiteApps::BOOKS)['locked_reason']);
        $this->assertFalse($apps->firstWhere('key', SuiteApps::BOOKS)['in_plan']);

        $this->getJson('/api/v1/suite/accounting')
            ->assertForbidden()
            ->assertSee('needs a paid Business Suite plan', false);

        // The bill page itself is never behind the paywall it sells.
        $plans = $this->getJson('/api/v1/suite/plans')->assertOk()->json('data');

        $this->assertSame('Business Suite', $plans[0]['name']);
        $this->assertSame([SuiteApps::BOOKS, SuiteApps::CRM], $plans[0]['apps']);
        $this->assertSame(45000, $plans[0]['price']);
    }

    public function test_paying_from_the_wallet_opens_the_apps_the_plan_sells(): void
    {
        $this->fund(60000);

        $response = $this->postJson('/api/v1/suite/subscription', ['suite_plan_id' => $this->plan->id])->assertOk();

        $response->assertJsonPath('data.subscription.status', SuiteSubscription::STATUS_ACTIVE);
        $response->assertJsonPath('data.subscription.price_paid', 45000);
        $this->assertSame(15000, $this->balance());

        $apps = collect($this->getJson('/api/v1/suite')->assertOk()->json('data.apps'));

        $this->assertTrue($apps->firstWhere('key', SuiteApps::BOOKS)['open']);
        $this->assertTrue($apps->firstWhere('key', SuiteApps::CRM)['open']);
        $this->assertFalse($apps->firstWhere('key', SuiteApps::DESK)['open'], 'Desk is not on this plan.');
        $this->assertSame(SuiteAvailability::LOCKED_PLAN, $apps->firstWhere('key', SuiteApps::DESK)['locked_reason']);

        $this->getJson('/api/v1/suite/accounting')->assertOk();
        $this->getJson('/api/v1/suite/desk')->assertForbidden()->assertSee("not part of this workspace's plan", false);

        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $this->owner->id,
            'reason' => WalletTransaction::REASON_SUITE_PLAN,
            'type' => WalletTransaction::TYPE_DEBIT,
            'amount' => 45000,
        ]);
    }

    public function test_the_purchase_raises_a_paid_invoice_and_the_seat_cap_follows_the_plan(): void
    {
        $this->fund(60000);

        $this->postJson('/api/v1/suite/subscription', ['suite_plan_id' => $this->plan->id])->assertOk();

        $invoice = SuiteBillingInvoice::query()->where('workspace_id', $this->workspace->id)->sole();

        $this->assertSame(SuiteBillingInvoice::STATUS_PAID, $invoice->status);
        $this->assertSame(45000, (int) $invoice->total);
        $this->assertSame(45000, (int) $invoice->amount_paid);
        $this->assertNotNull($invoice->payment_id);
        $this->assertSame(45000, (int) $invoice->items()->sole()->amount);

        $seats = $this->getJson('/api/v1/suite')->assertOk()->json('data.seats');

        $this->assertSame(25, $seats['allowed']);
        $this->assertSame('Business Suite', $seats['plan']);

        $billing = $this->getJson('/api/v1/suite/subscription')->assertOk()->json('data');

        $this->assertTrue($billing['licensed']);
        $this->assertSame('Business Suite', $billing['plan']['name']);
        $this->assertCount(1, $billing['invoices']);
    }

    public function test_a_wallet_that_cannot_pay_buys_nothing(): void
    {
        $this->fund(1000);

        $this->postJson('/api/v1/suite/subscription', ['suite_plan_id' => $this->plan->id])
            ->assertUnprocessable()
            ->assertJsonPath('error.details.wallet.0', 'Insufficient wallet balance.');

        $this->assertSame(1000, $this->balance());
        $this->assertSame(0, SuiteSubscription::query()->count());
        $this->getJson('/api/v1/suite/accounting')->assertForbidden();
    }

    public function test_a_retried_checkout_charges_once(): void
    {
        $this->fund(120000);

        $headers = ['Idempotency-Key' => 'suite-checkout-0001'];

        $this->postJson('/api/v1/suite/subscription', ['suite_plan_id' => $this->plan->id], $headers)->assertOk();
        $replay = $this->postJson('/api/v1/suite/subscription', ['suite_plan_id' => $this->plan->id], $headers);

        $replay->assertOk()->assertHeader('Idempotency-Replayed', 'true');
        $this->assertSame(75000, $this->balance());
        $this->assertSame(1, SuiteSubscription::query()->count());
    }

    public function test_renewing_adds_a_period_and_charges_again(): void
    {
        $this->fund(120000);

        $first = $this->postJson('/api/v1/suite/subscription', ['suite_plan_id' => $this->plan->id])
            ->assertOk()->json('data.subscription.period_end');

        $renewed = $this->postJson('/api/v1/suite/subscription/renew')->assertOk();

        $this->assertSame(30000, $this->balance());
        $this->assertTrue(Carbon::parse($renewed->json('data.subscription.period_end'))->greaterThan(Carbon::parse($first)));
        $this->assertSame(2, SuiteBillingInvoice::query()->count());

        $this->getJson('/api/v1/suite/accounting')->assertOk();
    }

    public function test_cancelling_closes_the_apps_on_the_spot(): void
    {
        $this->fund(60000);

        $this->postJson('/api/v1/suite/subscription', ['suite_plan_id' => $this->plan->id])->assertOk();
        $this->getJson('/api/v1/suite/accounting')->assertOk();

        $this->postJson('/api/v1/suite/subscription/cancel')->assertOk();

        $this->assertSame(15000, $this->balance(), 'A cancelled plan is not refunded on its own.');
        $this->getJson('/api/v1/suite/accounting')
            ->assertForbidden()
            ->assertSee('needs a paid Business Suite plan', false);

        $this->assertSame(
            SuiteSubscription::STATUS_CANCELLED,
            SuiteSubscription::query()->where('workspace_id', $this->workspace->id)->sole()->status,
        );
    }

    public function test_switching_plans_closes_the_licence_it_replaces(): void
    {
        $starter = SuitePlan::query()->create([
            'name' => 'Starter', 'slug' => 'suite-starter', 'price' => 15000, 'currency' => 'MMK',
            'billing_period' => SuitePlan::PERIOD_MONTHLY, 'seat_limit' => 5, 'is_public' => true, 'is_active' => true,
        ]);

        SuitePlanFeature::query()->create([
            'plan_id' => $starter->id, 'app' => SuiteApps::BOOKS, 'key' => 'included', 'value_numeric' => 1,
        ]);

        $this->fund(60000);

        $this->postJson('/api/v1/suite/subscription', ['suite_plan_id' => $this->plan->id])->assertOk();
        $this->postJson('/api/v1/suite/subscription', ['suite_plan_id' => $starter->id])->assertOk();

        $apps = collect($this->getJson('/api/v1/suite')->assertOk()->json('data.apps'));

        $this->assertTrue($apps->firstWhere('key', SuiteApps::BOOKS)['open']);
        $this->assertFalse($apps->firstWhere('key', SuiteApps::CRM)['open'], 'CRM was sold by the plan this replaced.');
        $this->assertSame(1, SuiteSubscription::query()->where('status', SuiteSubscription::STATUS_ACTIVE)->count());
    }

    public function test_an_agent_may_work_in_the_suite_but_not_spend_on_it(): void
    {
        $agent = User::factory()->create();

        SuiteMember::query()->create([
            'workspace_id' => $this->workspace->id,
            'user_id' => $agent->id,
            'role' => SuiteMember::ROLE_AGENT,
            'status' => SuiteMember::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);

        Sanctum::actingAs($agent);

        $this->postJson('/api/v1/suite/subscription', ['suite_plan_id' => $this->plan->id])->assertForbidden();
        $this->postJson('/api/v1/suite/subscription/cancel')->assertForbidden();
        $this->getJson('/api/v1/suite/plans')->assertOk();
    }

    public function test_a_trial_holds_the_suite_closed_until_the_platform_offers_one(): void
    {
        SuiteSubscription::query()->create([
            'workspace_id' => $this->workspace->id,
            'suite_plan_id' => $this->plan->id,
            'status' => SuiteSubscription::STATUS_TRIALING,
            'current_period_start' => now(),
            'current_period_end' => now()->addDays(7),
            'trial_ends_at' => now()->addDays(7),
        ]);

        $this->getJson('/api/v1/suite/accounting')->assertForbidden();

        config(['atutu.suite.trials_open_apps' => true]);

        $this->getJson('/api/v1/suite/accounting')->assertOk();
    }

    public function test_a_period_that_ran_out_is_not_a_licence(): void
    {
        $subscription = SuiteSubscription::query()->create([
            'workspace_id' => $this->workspace->id,
            'suite_plan_id' => $this->plan->id,
            'status' => SuiteSubscription::STATUS_ACTIVE,
            'current_period_start' => now()->subMonth(),
            'current_period_end' => now()->subDay(),
            'price_paid' => 45000,
            'currency' => 'MMK',
        ]);

        $this->assertFalse($subscription->isLicensed());
        $this->getJson('/api/v1/suite/accounting')->assertForbidden();

        $subscription->forceFill(['current_period_end' => now()->addWeek()])->save();

        $this->assertTrue($subscription->fresh()->isLicensed());
        $this->getJson('/api/v1/suite/accounting')->assertOk();
    }

    public function test_a_plan_the_platform_grants_opens_the_suite_without_a_wallet(): void
    {
        app(SuiteSubscriptionService::class)
            ->grant($this->workspace, $this->plan, 'Pilot with the owner');

        $this->assertSame(0, $this->balance());
        $this->getJson('/api/v1/suite/accounting')->assertOk();

        $invoice = SuiteBillingInvoice::query()->where('workspace_id', $this->workspace->id)->sole();

        $this->assertSame(SuiteBillingInvoice::STATUS_ISSUED, $invoice->status);
        $this->assertSame(0, (int) $invoice->amount_paid);
        $this->assertStringContainsString('Pilot with the owner', (string) $invoice->notes);
    }

    public function test_the_paywall_switch_leaves_an_unlicensed_workspace_open(): void
    {
        config(['atutu.suite.require_paid_plan' => false]);

        $apps = collect($this->getJson('/api/v1/suite')->assertOk()->json('data.apps'));

        $this->assertTrue($apps->firstWhere('key', SuiteApps::BOOKS)['open']);
        $this->assertTrue($apps->firstWhere('key', SuiteApps::BOOKS)['in_plan']);

        $this->getJson('/api/v1/suite/accounting')->assertOk();

        // Once the workspace holds a plan, that plan is the licence either way.
        $subscription = SuiteSubscription::query()->create([
            'workspace_id' => $this->workspace->id,
            'suite_plan_id' => $this->plan->id,
            'status' => SuiteSubscription::STATUS_ACTIVE,
            'current_period_start' => now(),
            'current_period_end' => now()->addMonth(),
        ]);

        $this->getJson('/api/v1/suite/accounting')->assertOk();
        $this->getJson('/api/v1/suite/desk')
            ->assertForbidden()
            ->assertSee("not part of this workspace's plan", false);

        $subscription->forceFill(['status' => SuiteSubscription::STATUS_CANCELLED])->save();

        $this->getJson('/api/v1/suite/accounting')->assertOk();
    }

    private function fund(int $amount): void
    {
        app(WalletService::class)->credit($this->owner, $amount, WalletTransaction::REASON_TOPUP, null, 'Top up');
    }

    private function balance(): int
    {
        return (int) Wallet::query()->where('user_id', $this->owner->id)->value('balance');
    }
}
