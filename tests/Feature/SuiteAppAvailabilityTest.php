<?php

namespace Tests\Feature;

use App\Modules\Applications\Services\ApplicationRegistry;
use App\Modules\Subscriptions\Models\SuitePlan;
use App\Modules\Subscriptions\Models\SuitePlanFeature;
use App\Modules\Subscriptions\Models\SuiteSubscription;
use App\Modules\Subscriptions\Models\SuiteSubscriptionItem;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\SuiteApps;
use App\Modules\Suite\Support\SuiteAvailability;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * What a workspace may open, as opposed to what a seat may do inside it.
 *
 * Enablement is the tenant's switch and the plan is the platform's; either one
 * closing an app is enough to lock it, and both stay silent until they are
 * actually used, so a workspace predating licensing loses nothing.
 */
class SuiteAppAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    private SuiteWorkspace $workspace;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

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

        Sanctum::actingAs($this->owner);
    }

    public function test_every_app_stays_open_until_something_actually_switches_one_off(): void
    {
        $apps = collect($this->getJson('/api/v1/suite')->assertOk()->json('data.apps'));

        foreach (SuiteApps::slugs() as $app) {
            $row = $apps->firstWhere('key', $app);

            $this->assertTrue($row['open'], $app.' should open with no enablement rows and no subscription.');
            $this->assertTrue($row['enabled']);
            $this->assertTrue($row['in_plan']);
            $this->assertNull($row['locked_reason']);
        }

        $this->getJson('/api/v1/suite/crm')->assertOk();
    }

    public function test_an_app_the_workspace_closed_is_reported_and_refused(): void
    {
        $registry = app(ApplicationRegistry::class);

        foreach (SuiteApps::slugs() as $app) {
            $registry->enable($this->workspace, $app);
        }

        $registry->disable($this->workspace, SuiteApps::CRM);

        $crm = collect($this->getJson('/api/v1/suite')->assertOk()->json('data.apps'))
            ->firstWhere('key', SuiteApps::CRM);

        $this->assertFalse($crm['open']);
        $this->assertFalse($crm['enabled']);
        $this->assertTrue($crm['in_plan']);
        $this->assertSame(SuiteAvailability::LOCKED_DISABLED, $crm['locked_reason']);

        // The tile is still listed, because an owner who closed it has to be able
        // to find it again; the refusal is what actually protects the data.
        $this->assertContains(SuiteApps::CRM, array_column($this->getJson('/api/v1/suite')->json('data.apps'), 'key'));

        $this->getJson('/api/v1/suite/crm')
            ->assertForbidden()
            ->assertSee('switched off for this workspace', false);
    }

    public function test_an_app_the_plan_does_not_sell_is_locked_by_the_plan(): void
    {
        $this->subscribe(['accounting' => ['documents_monthly_limit' => 500]]);

        $apps = collect($this->getJson('/api/v1/suite')->assertOk()->json('data.apps'));

        $this->assertTrue($apps->firstWhere('key', SuiteApps::BOOKS)['open']);

        $crm = $apps->firstWhere('key', SuiteApps::CRM);
        $this->assertFalse($crm['open']);
        $this->assertTrue($crm['enabled'], 'The workspace never closed CRM; the plan did.');
        $this->assertFalse($crm['in_plan']);
        $this->assertSame(SuiteAvailability::LOCKED_PLAN, $crm['locked_reason']);

        $this->getJson('/api/v1/suite/crm')
            ->assertForbidden()
            ->assertSee("not part of this workspace's plan", false);
    }

    public function test_an_addon_item_unlocks_the_app_its_plan_excludes(): void
    {
        $subscription = $this->subscribe(['accounting' => ['documents_monthly_limit' => 500]]);

        $subscription->items()->create([
            'kind' => SuiteSubscriptionItem::KIND_ADDON_APP,
            'app' => SuiteApps::CRM,
            'price' => 5000,
            'currency' => 'MMK',
        ]);

        $apps = collect($this->getJson('/api/v1/suite')->assertOk()->json('data.apps'));

        $this->assertTrue($apps->firstWhere('key', SuiteApps::CRM)['open']);

        $this->getJson('/api/v1/suite/crm')->assertOk();
    }

    public function test_closing_an_app_never_lowers_the_authority_a_seat_already_holds(): void
    {
        // A viewer may not write CRM whether the app is open or closed: the two
        // floors are asked in order, and the app switch does not promote anyone.
        app(ApplicationRegistry::class)->disable($this->workspace, SuiteApps::CRM);

        SuiteMember::query()->where('user_id', $this->owner->id)->update(['role' => SuiteMember::ROLE_VIEWER]);

        $this->getJson('/api/v1/suite/crm')->assertForbidden();
    }

    private function subscribe(array $features): SuiteSubscription
    {
        $plan = SuitePlan::query()->create([
            'name' => 'Suite Starter', 'slug' => 'starter-'.uniqid(),
            'price' => 15000, 'currency' => 'MMK', 'billing_period' => SuitePlan::PERIOD_MONTHLY,
        ]);

        foreach ($features as $app => $rows) {
            foreach ($rows as $key => $value) {
                SuitePlanFeature::query()->create([
                    'plan_id' => $plan->id, 'app' => $app, 'key' => $key, 'value_numeric' => $value,
                ]);
            }
        }

        return SuiteSubscription::query()->create([
            'suite_plan_id' => $plan->id,
            'status' => SuiteSubscription::STATUS_ACTIVE,
            'current_period_start' => now()->startOfMonth(),
            'current_period_end' => now()->endOfMonth(),
            'workspace_id' => $this->workspace->id,
        ]);
    }
}
