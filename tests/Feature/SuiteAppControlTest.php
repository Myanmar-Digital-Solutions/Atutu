<?php

namespace Tests\Feature;

use App\Modules\Applications\Models\ApplicationFavorite;
use App\Modules\Applications\Models\OrganizationApplication;
use App\Modules\Subscriptions\Models\SuitePlan;
use App\Modules\Subscriptions\Models\SuitePlanFeature;
use App\Modules\Subscriptions\Models\SuiteSubscription;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\SuiteApps;
use App\Modules\Suite\Support\SuiteAvailability;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The switches a workspace runs itself: what is on, and what this person keeps
 * at the front of the launcher.
 */
class SuiteAppControlTest extends TestCase
{
    use RefreshDatabase;

    private SuiteWorkspace $workspace;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();

        $this->workspace = SuiteWorkspace::query()->create([
            'name' => 'Shwe Swan Trading', 'slug' => 'shwe-sw', 'category' => 'wholesale',
            'status' => 'active', 'owner_id' => $this->owner->id,
        ]);

        $this->seat($this->owner, SuiteMember::ROLE_OWNER);

        Sanctum::actingAs($this->owner);
    }

    public function test_the_owner_closes_an_app_and_the_switch_keeps_who_moved_it(): void
    {
        $this->patchJson('/api/v1/suite/apps/'.SuiteApps::CRM, ['enabled' => false])
            ->assertOk()
            ->assertJsonPath('data.enabled', false)
            ->assertJsonPath('data.open', false)
            ->assertJsonPath('data.locked_reason', SuiteAvailability::LOCKED_DISABLED);

        $this->getJson('/api/v1/suite/crm')->assertForbidden();

        // The row keeps the hand that moved the switch, so a workspace with five
        // admins can still ask who closed the pipeline.
        $this->assertNotNull(
            OrganizationApplication::query()
                ->where('workspace_id', $this->workspace->id)
                ->where('app', SuiteApps::CRM)
                ->value('changed_by_member_id'),
        );
    }

    public function test_reopening_an_app_uses_the_same_switch_the_launcher_reads(): void
    {
        $this->patchJson('/api/v1/suite/apps/'.SuiteApps::CRM, ['enabled' => false])->assertOk();
        $this->getJson('/api/v1/suite/crm')->assertForbidden();

        $this->patchJson('/api/v1/suite/apps/'.SuiteApps::CRM, ['enabled' => true])
            ->assertOk()
            ->assertJsonPath('data.open', true);

        $this->getJson('/api/v1/suite/crm')->assertOk();

        $apps = collect($this->getJson('/api/v1/suite')->assertOk()->json('data.apps'));
        $this->assertTrue($apps->firstWhere('key', SuiteApps::CRM)['open']);
    }

    public function test_opening_an_app_the_plan_does_not_sell_still_leaves_it_locked(): void
    {
        $this->subscribe(['accounting' => ['documents_monthly_limit' => 100]]);

        $this->patchJson('/api/v1/suite/apps/'.SuiteApps::DESK, ['enabled' => true])
            ->assertOk()
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.open', false)
            ->assertJsonPath('data.locked_reason', SuiteAvailability::LOCKED_PLAN);

        $this->getJson('/api/v1/suite/desk')->assertForbidden();
    }

    public function test_a_manager_may_not_switch_an_app_for_everyone(): void
    {
        $manager = User::factory()->create();
        $seat = $this->seat($manager, SuiteMember::ROLE_MANAGER);

        Sanctum::actingAs($manager);

        $this->patchJson('/api/v1/suite/apps/'.SuiteApps::CRM, ['enabled' => false])
            ->assertForbidden()
            ->assertSee('workspace admin or the owner', false);

        // They may still star one for themselves: that changes nobody else's screen.
        $this->postJson('/api/v1/suite/apps/'.SuiteApps::CRM.'/favorite')->assertCreated();

        $this->assertTrue(
            ApplicationFavorite::query()
                ->where('workspace_id', $this->workspace->id)
                ->where('user_id', $seat->user_id)
                ->where('app', SuiteApps::CRM)
                ->exists(),
        );
    }

    public function test_a_star_is_one_persons_ordering_and_not_anothers(): void
    {
        $teammate = User::factory()->create();
        $this->seat($teammate, SuiteMember::ROLE_AGENT);

        $this->postJson('/api/v1/suite/apps/'.SuiteApps::BOOKS.'/favorite')->assertCreated();

        $apps = collect($this->getJson('/api/v1/suite')->assertOk()->json('data.apps'));
        $this->assertTrue($apps->firstWhere('key', SuiteApps::BOOKS)['favorite']);

        Sanctum::actingAs($teammate);

        $apps = collect($this->getJson('/api/v1/suite')->assertOk()->json('data.apps'));
        $this->assertFalse($apps->firstWhere('key', SuiteApps::BOOKS)['favorite']);

        $this->deleteJson('/api/v1/suite/apps/'.SuiteApps::BOOKS.'/favorite')
            ->assertOk()
            ->assertJsonPath('data.favorite', false);

        Sanctum::actingAs($this->owner);

        $this->postJson('/api/v1/suite/apps/'.SuiteApps::BOOKS.'/favorite')->assertCreated();

        $this->deleteJson('/api/v1/suite/apps/'.SuiteApps::BOOKS.'/favorite')->assertOk();

        $this->assertSame(0, ApplicationFavorite::query()->count());
    }

    public function test_an_app_outside_the_suite_has_no_switch(): void
    {
        $this->patchJson('/api/v1/suite/apps/mail', ['enabled' => false])->assertNotFound();
        $this->postJson('/api/v1/suite/apps/mail/favorite')->assertNotFound();
    }

    public function test_a_switch_without_a_direction_is_refused(): void
    {
        $this->patchJson('/api/v1/suite/apps/'.SuiteApps::CRM, ['enabled' => 'perhaps'])
            ->assertUnprocessable()
            ->assertJsonPath('error.message', 'Say whether the app should be switched on or off.');
    }

    private function seat(User $user, string $role): SuiteMember
    {
        return SuiteMember::query()->create([
            'workspace_id' => $this->workspace->id,
            'user_id' => $user->id,
            'role' => $role,
            'status' => SuiteMember::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);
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
