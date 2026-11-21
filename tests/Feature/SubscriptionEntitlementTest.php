<?php

namespace Tests\Feature;

use App\Modules\Subscriptions\Models\SuitePlan;
use App\Modules\Subscriptions\Models\SuitePlanFeature;
use App\Modules\Subscriptions\Models\SuiteSubscription;
use App\Modules\Subscriptions\Services\EntitlementService;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SubscriptionEntitlementTest extends TestCase
{
    use RefreshDatabase;

    private SuiteWorkspace $workspace;

    private EntitlementService $entitlements;

    protected function setUp(): void
    {
        parent::setUp();

        $this->workspace = SuiteWorkspace::query()->create([
            'name' => 'Trader', 'slug' => 'trader', 'status' => 'active', 'owner_id' => User::factory()->create()->id,
        ]);

        $this->entitlements = app(EntitlementService::class);
    }

    private function subscribe(array $features = []): SuiteSubscription
    {
        $plan = SuitePlan::query()->create([
            'name' => 'Suite Business', 'slug' => 'suite-business-'.uniqid(),
            'price' => 45000, 'currency' => 'MMK', 'billing_period' => SuitePlan::PERIOD_MONTHLY,
        ]);

        foreach ($features as $app => $feature) {
            foreach ($feature as $key => $value) {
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

    public function test_a_workspace_without_a_subscription_has_no_features(): void
    {
        $this->assertNull($this->entitlements->feature($this->workspace, 'accounting', 'documents_monthly_limit'));
        $this->assertFalse($this->entitlements->includesApp($this->workspace, 'accounting'));
        $this->assertTrue($this->entitlements->withinLimit($this->workspace, 'accounting', 'documents_monthly_limit'));
    }

    public function test_plan_features_are_read_from_the_active_subscription(): void
    {
        $this->subscribe(['accounting' => ['documents_monthly_limit' => 5]]);

        $this->assertSame(5, $this->entitlements->feature($this->workspace, 'accounting', 'documents_monthly_limit'));
        $this->assertTrue($this->entitlements->includesApp($this->workspace, 'accounting'));
    }

    public function test_usage_meters_accumulate_per_period(): void
    {
        $this->subscribe(['accounting' => ['documents_monthly_limit' => 3]]);

        $this->entitlements->consume($this->workspace, 'accounting', 'documents_monthly_limit');
        $this->entitlements->consume($this->workspace, 'accounting', 'documents_monthly_limit');

        $this->assertSame(2, $this->entitlements->usage($this->workspace, 'accounting', 'documents_monthly_limit'));
        $this->assertTrue($this->entitlements->withinLimit($this->workspace, 'accounting', 'documents_monthly_limit'));

        $this->entitlements->consume($this->workspace, 'accounting', 'documents_monthly_limit');

        $this->assertFalse($this->entitlements->withinLimit($this->workspace, 'accounting', 'documents_monthly_limit'));
    }

    public function test_an_unlimited_meter_never_blocks(): void
    {
        $this->subscribe();

        $this->assertTrue($this->entitlements->withinLimit($this->workspace, 'crm', 'sms_monthly_limit'));
    }
}
