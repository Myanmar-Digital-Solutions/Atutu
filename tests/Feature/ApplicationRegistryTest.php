<?php

namespace Tests\Feature;

use App\Modules\Applications\Models\ApplicationFavorite;
use App\Modules\Applications\Services\ApplicationRegistry;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\SuiteApps;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApplicationRegistryTest extends TestCase
{
    use RefreshDatabase;

    private SuiteWorkspace $workspace;

    private ApplicationRegistry $registry;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();

        $this->workspace = SuiteWorkspace::query()->create([
            'name' => 'Trader', 'slug' => 'trader', 'status' => 'active', 'owner_id' => $this->owner->id,
        ]);

        $this->registry = app(ApplicationRegistry::class);
    }

    public function test_every_registered_app_opens_while_enablement_is_untouched(): void
    {
        $this->assertSame(SuiteApps::slugs(), $this->registry->enabledApps($this->workspace));
        $this->assertTrue($this->registry->isAvailable($this->workspace, SuiteApps::CRM));
    }

    public function test_disabling_one_app_switches_the_workspace_to_explicit_mode(): void
    {
        // Mirror the seeder's backfill: once any enablement row exists the whole
        // workspace runs in explicit mode, so every app needs its own row.
        foreach (SuiteApps::slugs() as $slug) {
            $this->registry->enable($this->workspace, $slug);
        }

        $this->registry->disable($this->workspace, SuiteApps::HELP_CENTER);

        $this->assertFalse($this->registry->isAvailable($this->workspace, SuiteApps::HELP_CENTER));

        $enabled = $this->registry->enabledApps($this->workspace);

        $this->assertNotContains(SuiteApps::HELP_CENTER, $enabled);
        $this->assertContains(SuiteApps::CRM, $enabled);
    }

    public function test_re_enabling_restores_the_app(): void
    {
        $this->registry->disable($this->workspace, SuiteApps::CRM);
        $this->registry->enable($this->workspace, SuiteApps::CRM);

        $this->assertTrue($this->registry->isAvailable($this->workspace, SuiteApps::CRM));
    }

    public function test_an_unknown_app_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->registry->enable($this->workspace, 'not-an-app');
    }

    public function test_favorites_are_per_person_and_per_workspace(): void
    {
        $this->registry->favorite($this->workspace, $this->owner->id, SuiteApps::BOOKS);
        $this->registry->favorite($this->workspace, $this->owner->id, SuiteApps::BOOKS);

        $this->assertSame(1, ApplicationFavorite::query()->count());

        $this->registry->unfavorite($this->workspace, $this->owner->id, SuiteApps::BOOKS);

        $this->assertSame(0, ApplicationFavorite::query()->count());
    }
}
