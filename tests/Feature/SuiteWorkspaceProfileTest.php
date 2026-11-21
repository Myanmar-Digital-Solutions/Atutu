<?php

namespace Tests\Feature;

use App\Modules\Applications\Models\OrganizationApplication;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\SuiteApps;
use App\Modules\Suite\Support\SuiteAvailability;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A workspace opens with the apps its profile points at, not with everything the
 * platform happens to have built.
 */
class SuiteWorkspaceProfileTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();

        Sanctum::actingAs($this->owner);
    }

    public function test_a_gold_counter_opens_the_apps_a_counter_needs_and_no_other(): void
    {
        $this->postJson('/api/v1/suite/workspaces', [
            'name' => 'Shwe Daung Jewellery',
            'category' => 'retail',
        ])->assertCreated();

        $apps = collect($this->getJson('/api/v1/suite')->assertOk()->json('data.apps'));

        foreach ([SuiteApps::BOOKS, SuiteApps::GOLD_POS, SuiteApps::CRM] as $app) {
            $this->assertTrue($apps->firstWhere('key', $app)['open'], $app.' belongs in a retail starter set.');
        }

        foreach ([SuiteApps::PEOPLE, SuiteApps::DESK, SuiteApps::HELP_CENTER] as $app) {
            $row = $apps->firstWhere('key', $app);

            $this->assertFalse($row['open']);
            $this->assertSame(SuiteAvailability::LOCKED_DISABLED, $row['locked_reason']);
        }

        $this->getJson('/api/v1/suite/gold-pos')->assertOk();
        $this->getJson('/api/v1/suite/people')->assertForbidden();
    }

    public function test_the_creator_can_name_the_apps_instead_of_trusting_the_profile(): void
    {
        $this->postJson('/api/v1/suite/workspaces', [
            'name' => 'Bagan Freight',
            'category' => 'logistics',
            'apps' => [SuiteApps::BOOKS, SuiteApps::PEOPLE],
        ])->assertCreated();

        $apps = collect($this->getJson('/api/v1/suite')->assertOk()->json('data.apps'));

        $this->assertTrue($apps->firstWhere('key', SuiteApps::PEOPLE)['open']);
        $this->assertFalse($apps->firstWhere('key', SuiteApps::DESK)['open']);
        $this->assertFalse($apps->firstWhere('key', SuiteApps::GOLD_POS)['open']);

        // The owner's choice is recorded as the owner's, so the switch has an
        // author rather than arriving out of nowhere.
        $this->assertSame(2, OrganizationApplication::query()->where('status', OrganizationApplication::STATUS_ENABLED)->count());
        $this->assertNotNull(OrganizationApplication::query()->where('app', SuiteApps::PEOPLE)->value('changed_by_member_id'));
    }

    public function test_an_unfamiliar_profile_still_opens_the_two_apps_every_business_needs(): void
    {
        $workspace = SuiteWorkspace::query()->create([
            'name' => 'Unknown Trade', 'slug' => 'unknown-trade', 'category' => 'other',
        ]);

        $this->assertSame([SuiteApps::BOOKS, SuiteApps::CRM], SuiteApps::starterApps($workspace->category));
    }

    public function test_an_app_the_suite_has_not_built_is_not_accepted_as_a_starter(): void
    {
        $this->postJson('/api/v1/suite/workspaces', [
            'name' => 'Dreaming Big',
            'apps' => [SuiteApps::CRM, 'mail'],
        ])->assertUnprocessable()->assertJsonPath('error.message', 'That app is not part of the Business Suite yet.');

        $this->postJson('/api/v1/suite/workspaces', ['name' => 'No Apps', 'apps' => []])
            ->assertUnprocessable()
            ->assertJsonPath('error.message', 'Choose at least one app — a workspace with nothing open cannot be used.');

        $this->assertSame(0, SuiteWorkspace::query()->count());
    }

    public function test_relabelling_the_profile_never_closes_an_app_already_opened(): void
    {
        $workspaceId = $this->postJson('/api/v1/suite/workspaces', [
            'name' => 'Mandalay Meals',
            'category' => 'food',
        ])->assertCreated()->json('data.workspace.id');

        $this->patchJson('/api/v1/suite/workspace', ['category' => 'construction'])
            ->assertOk()
            ->assertJsonPath('data.workspace.category', 'construction');

        // The counter the kitchen was using is still there: the profile is asked
        // once at creation, and afterwards only the owner touches the switches.
        $apps = collect($this->getJson('/api/v1/suite')->assertOk()->json('data.apps'));

        $this->assertTrue($apps->firstWhere('key', SuiteApps::GOLD_POS)['open']);

        $this->getJson('/api/v1/suite/gold-pos')->assertOk();
    }

    public function test_every_profile_names_apps_that_actually_exist(): void
    {
        // The profile map and the workspace categories are kept in step by hand,
        // so this is the check that a new category is not silently dropped to the
        // universal set — and that no profile promises a tile with no routes.
        $this->assertEqualsCanonicalizing(SuiteWorkspace::CATEGORIES, array_keys(SuiteApps::PROFILES));

        foreach (SuiteWorkspace::CATEGORIES as $category) {
            $starter = SuiteApps::starterApps($category);

            $this->assertNotEmpty($starter, $category.' needs at least one app.');
            $this->assertContains(SuiteApps::BOOKS, $starter);

            foreach ($starter as $app) {
                $this->assertTrue(SuiteApps::isBuilt($app), $category.' opened '.$app.', which is not built.');
            }
        }
    }

    public function test_a_workspace_seeded_without_enablement_rows_keeps_every_app(): void
    {
        // Workspaces the seller backfill and the registry seeder produced hold no
        // enablement rows of their own, so opening the suite must not take an app
        // away from a business that was already using it.
        $workspace = SuiteWorkspace::query()->create([
            'name' => 'Legacy Trader', 'slug' => 'legacy-trader', 'category' => 'retail', 'owner_id' => $this->owner->id,
        ]);

        SuiteMember::query()->create([
            'workspace_id' => $workspace->id,
            'user_id' => $this->owner->id,
            'role' => SuiteMember::ROLE_OWNER,
            'status' => SuiteMember::STATUS_ACTIVE,
        ]);

        $apps = collect($this->getJson('/api/v1/suite')->assertOk()->json('data.apps'));

        $this->assertCount(count(SuiteApps::slugs()), $apps->filter(fn (array $row): bool => $row['open']));
    }
}
