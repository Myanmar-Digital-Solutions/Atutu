<?php

namespace Tests\Feature;

use App\Modules\Subscriptions\Models\SuiteBillingInvoice;
use App\Modules\Subscriptions\Models\SuitePlan;
use App\Modules\Subscriptions\Models\SuitePlanFeature;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\SuiteApps;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The paywall as a person at a desk meets it: the launcher says why the shelves are
 * closed, the bill page takes the order, and the console can grant a licence without
 * reaching into anybody's wallet. Same services as the API, so the screens cannot
 * offer a plan the token-holding client would be refused.
 */
class SuitePlanWebTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private SuiteWorkspace $workspace;

    private SuitePlan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        config(['atutu.suite.require_paid_plan' => true]);

        $this->owner = User::factory()->create();
        $this->actingAs($this->owner, 'web');

        $this->post('/suite/create', [
            'name' => 'Golden Valley Trading',
            'category' => 'services',
        ])->assertRedirect(route('suite.home'));

        $this->workspace = SuiteWorkspace::query()->where('name', 'Golden Valley Trading')->firstOrFail();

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
    }

    public function test_the_launcher_names_the_plan_as_the_thing_that_is_missing(): void
    {
        $this->get('/suite')->assertOk()->assertSee('The suite needs a paid plan');

        $this->get('/suite/app/'.SuiteApps::BOOKS)
            ->assertRedirect(route('suite.home'))
            ->assertSessionHas('suite_notice', SuiteApps::name(SuiteApps::BOOKS).' needs a paid Business Suite plan. Choose one from Plans and billing.');

        // The bill page is how the apps are unlocked, so it is never locked itself.
        $this->get('/suite/plans')->assertOk()->assertSee('Business Suite');
    }

    public function test_paying_from_the_browser_opens_the_apps_the_plan_sells(): void
    {
        $this->fund(60000);

        $this->post('/suite/plans/'.$this->plan->id.'/subscribe')
            ->assertRedirect(route('suite.plans'));

        $this->assertStringContainsString('Business Suite is open until', (string) session('suite_notice'));
        $this->assertStringContainsString('Ks 45,000 paid from your wallet', (string) session('suite_notice'));
        $this->assertSame(15000, $this->balance());

        $this->get('/suite/app/'.SuiteApps::BOOKS)->assertOk();
        $this->get('/suite/app/'.SuiteApps::DESK)
            ->assertRedirect(route('suite.home'))
            ->assertSessionHas('suite_notice', SuiteApps::name(SuiteApps::DESK).' is not part of this workspace’s plan.');

        $this->get('/suite/plans')
            ->assertOk()
            ->assertSee('What this workspace pays for')
            ->assertSee('Cancel the plan');

        $invoice = SuiteBillingInvoice::query()->where('workspace_id', $this->workspace->id)->latest('id')->firstOrFail();

        $this->assertSame(SuiteBillingInvoice::STATUS_PAID, $invoice->status);
        $this->assertSame(45000, (int) $invoice->total);
    }

    public function test_a_short_wallet_is_answered_before_anything_is_charged(): void
    {
        $this->post('/suite/plans/'.$this->plan->id.'/subscribe')
            ->assertSessionHasErrors('wallet');

        $this->assertSame(0, $this->balance());
        $this->assertSame(0, SuiteBillingInvoice::query()->count());
        $this->get('/suite/app/'.SuiteApps::BOOKS)->assertRedirect(route('suite.home'));
    }

    public function test_an_agent_seat_reads_the_bill_but_does_not_pay_it(): void
    {
        $agent = User::factory()->create();

        SuiteMember::query()->create([
            'workspace_id' => $this->workspace->id,
            'user_id' => $agent->id,
            'role' => SuiteMember::ROLE_AGENT,
            'status' => SuiteMember::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);

        $this->fund(60000);
        $this->actingAs($agent, 'web');

        $this->get('/suite/plans')->assertOk()->assertSee('not change it');
        $this->post('/suite/plans/'.$this->plan->id.'/subscribe')->assertForbidden();
        $this->post('/suite/subscription/renew')->assertForbidden();
        $this->post('/suite/subscription/cancel')->assertForbidden();

        $this->assertSame(60000, $this->balance());
    }

    public function test_cancelling_in_the_browser_closes_the_apps_on_the_spot(): void
    {
        $this->fund(90000);

        $this->post('/suite/plans/'.$this->plan->id.'/subscribe')->assertRedirect(route('suite.plans'));
        $this->get('/suite/app/'.SuiteApps::BOOKS)->assertOk();

        $this->post('/suite/subscription/cancel')
            ->assertRedirect(route('suite.plans'))
            ->assertSessionHas('suite_notice', 'The plan is cancelled, and the apps it sells are closed from now on.');

        $this->get('/suite/app/'.SuiteApps::BOOKS)
            ->assertRedirect(route('suite.home'))
            ->assertSessionHas('suite_notice');

        // Cancelling closes the licence early; the period already bought is not refunded.
        $this->assertSame(45000, $this->balance());
    }

    public function test_the_console_grants_a_plan_without_touching_a_wallet(): void
    {
        $this->get('/suite')->assertOk()->assertSee('The suite needs a paid plan');

        $admin = User::factory()->admin()->create();
        $this->actingAs($admin, 'web');

        $this->get(route('admin.suite.show', $this->workspace))
            ->assertOk()
            ->assertSee('The licence');

        $this->post(route('admin.suite.plan.grant', $this->workspace), [
            'suite_plan_id' => $this->plan->id,
            'note' => 'Pilot, fee waived',
        ])->assertRedirect(route('admin.suite.show', $this->workspace));

        $invoice = SuiteBillingInvoice::query()
            ->where('workspace_id', $this->workspace->id)
            ->latest('id')
            ->firstOrFail();

        $this->assertSame(SuiteBillingInvoice::STATUS_ISSUED, $invoice->status);
        $this->assertStringContainsString('Pilot, fee waived', (string) $invoice->notes);
        $this->assertSame(0, (int) $invoice->amount_paid);
        $this->assertSame(0, $this->balance(), 'A grant moves no wallet.');
        $this->assertSame(0, WalletTransaction::query()->count());

        $this->get(route('admin.suite.show', $this->workspace))
            ->assertOk()
            ->assertSee('Business Suite');

        // The licence is what the grant bought, so the merchant side opens with it.
        $this->actingAs($this->owner, 'web');

        $this->get('/suite/app/'.SuiteApps::BOOKS)->assertOk();
        $this->get('/suite')->assertOk()->assertDontSee('The suite needs a paid plan');
        $this->get('/suite/plans')->assertOk()->assertSee('What this workspace pays for');
    }

    private function fund(int $amount): void
    {
        app(WalletService::class)->credit(
            $this->owner,
            $amount,
            WalletTransaction::REASON_TOPUP,
            null,
            'Top up',
        );
    }

    private function balance(): int
    {
        return (int) Wallet::query()->where('user_id', $this->owner->id)->value('balance');
    }
}
