<?php

namespace Tests\Feature;

use App\Modules\GoldPos\Services\PawnService;
use App\Modules\GoldPos\Support\GoldUnits;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteSetting;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\SuiteApps;
use App\Modules\Suite\Support\SuitePortal;
use App\Modules\Suite\Support\SuiteSettings;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * What a workspace may customise inside an app, and nothing beyond that list.
 */
class SuiteAppSettingsTest extends TestCase
{
    use RefreshDatabase;

    private SuiteWorkspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();

        $owner = User::factory()->create();

        $this->workspace = SuiteWorkspace::query()->create([
            'name' => 'Shwe Swan Trading', 'slug' => 'shwe-sw', 'category' => 'wholesale',
            'status' => 'active', 'owner_id' => $owner->id,
        ]);

        SuiteMember::query()->create([
            'workspace_id' => $this->workspace->id,
            'user_id' => $owner->id,
            'role' => SuiteMember::ROLE_OWNER,
            'status' => SuiteMember::STATUS_ACTIVE,
        ]);

        Sanctum::actingAs($owner);
    }

    public function test_opening_a_door_is_a_setting_the_app_actually_reads(): void
    {
        $this->patchJson('/api/v1/suite/settings/'.SuiteApps::CRM, [
            'settings' => ['web_to_lead' => true, 'web_to_lead_owner' => 7],
        ])
            ->assertOk()
            ->assertJsonPath('data.effective.web_to_lead', true)
            ->assertJsonPath('data.effective.web_to_lead_owner', 7);

        $this->assertTrue(SuitePortal::isOpen($this->workspace, SuiteApps::CRM));
    }

    public function test_a_key_the_app_never_promised_to_read_is_refused(): void
    {
        $this->patchJson('/api/v1/suite/settings/'.SuiteApps::CRM, [
            'settings' => ['web_to_lead' => true, 'auto_assign_round_robin' => true],
        ])
            ->assertUnprocessable()
            ->assertJsonPath('error.message', 'Not a CRM setting: auto_assign_round_robin.');

        $this->assertNull(
            SuiteSetting::query()->where('workspace_id', $this->workspace->id)->first(),
            'A refused write must not leave half a settings row behind.',
        );
    }

    public function test_an_app_whose_options_live_in_real_tables_says_so(): void
    {
        $this->patchJson('/api/v1/suite/settings/'.SuiteApps::BOOKS, ['settings' => ['currency' => 'USD']])
            ->assertUnprocessable()
            ->assertJsonPath('error.message', 'Books keeps its options inside the app, so there is nothing to set here.');
    }

    public function test_a_value_outside_its_declared_shape_is_refused(): void
    {
        $refused = $this->patchJson('/api/v1/suite/settings/'.SuiteApps::PEOPLE, [
            'settings' => ['workday_hours' => 40],
        ])->assertUnprocessable();

        $this->assertArrayHasKey('settings.workday_hours', (array) $refused->json('error.details'));

        $this->patchJson('/api/v1/suite/settings/'.SuiteApps::PEOPLE, [
            'settings' => ['workday_start' => '25:70'],
        ])->assertUnprocessable();

        // A policy the app can use is written as the app reads it.
        $this->patchJson('/api/v1/suite/settings/'.SuiteApps::PEOPLE, [
            'settings' => ['workday_start' => '08:30', 'workday_hours' => 9, 'late_grace_minutes' => 15],
        ])
            ->assertOk()
            ->assertJsonPath('data.settings.workday_start', '08:30')
            ->assertJsonPath('data.settings.workday_hours', 9);
    }

    public function test_a_shop_restates_a_rung_of_the_weight_ladder_and_the_counter_reads_it(): void
    {
        $this->patchJson('/api/v1/suite/settings/'.SuiteApps::GOLD_POS, [
            'settings' => ['units' => ['petha' => 1_020_600]],
        ])
            ->assertOk()
            ->assertJsonPath('data.effective.units.petha', 1_020_600);

        $units = GoldUnits::units($this->goldPolicy());

        $this->assertSame(1_020_600, $units['petha']['ug'], 'The bench that weighed its own way keeps its figure.');
        $this->assertSame(GoldUnits::UNITS['kyattha']['ug'], $units['kyattha']['ug'], 'The rest of the ladder stays published.');

        // A rung set back to zero is the shop withdrawing its own figure.
        $this->patchJson('/api/v1/suite/settings/'.SuiteApps::GOLD_POS, [
            'settings' => ['units' => ['petha' => 0]],
        ])->assertOk();

        $this->assertSame([], $this->goldPolicy()['units'] ?? []);
        $this->assertSame(GoldUnits::UNITS['petha']['ug'], GoldUnits::units($this->goldPolicy())['petha']['ug']);
    }

    public function test_a_weight_the_ladder_does_not_name_is_refused(): void
    {
        $this->patchJson('/api/v1/suite/settings/'.SuiteApps::GOLD_POS, [
            'settings' => ['units' => ['gram' => 1_000_000]],
        ])->assertUnprocessable();

        $this->assertNull(
            SuiteSetting::query()->where('workspace_id', $this->workspace->id)
                ->where('app', SuiteApps::GOLD_POS)->first(),
            'A rung nobody sells must not become a settings row.',
        );
    }

    /**
     * The pledging terms are the shop's money rules, not the platform's, and the
     * pawn desk reads them from the same bag the counter's weights live in.
     */
    public function test_a_shop_sets_its_own_pledging_terms_and_the_pawn_desk_reads_them(): void
    {
        $this->patchJson('/api/v1/suite/settings/'.SuiteApps::GOLD_POS, [
            'settings' => ['pawn_term_days' => 45, 'pawn_interest_bps' => 250, 'pawn_advance_pct' => 60],
        ])
            ->assertOk()
            ->assertJsonPath('data.effective.pawn_term_days', 45)
            ->assertJsonPath('data.settings.pawn_advance_pct', 60);

        $this->assertSame(
            ['pawn_term_days' => 45, 'pawn_interest_bps' => 250, 'pawn_advance_pct' => 60],
            app(PawnService::class)->terms($this->workspace),
        );

        // A term of no days is not a slower shop, it is a mistake on a counter.
        $this->patchJson('/api/v1/suite/settings/'.SuiteApps::GOLD_POS, [
            'settings' => ['pawn_term_days' => 0],
        ])->assertUnprocessable();
    }

    private function goldPolicy(): array
    {
        $stored = SuiteSetting::query()
            ->where('workspace_id', $this->workspace->id)
            ->where('app', SuiteApps::GOLD_POS)
            ->first();

        return SuiteSettings::merged(SuiteApps::GOLD_POS, (array) ($stored->settings ?? []));
    }

    public function test_the_launcher_carries_the_vocabulary_a_settings_form_needs(): void
    {
        $apps = collect($this->getJson('/api/v1/suite')->assertOk()->json('data.apps'));

        $people = $apps->firstWhere('key', SuiteApps::PEOPLE);

        $this->assertSame(
            ['workday_start', 'workday_hours', 'late_grace_minutes'],
            array_column($people['settings_schema'], 'key'),
        );
        $this->assertSame('09:00', $people['settings']['workday_start']);
        // This workspace was created without the service, so it holds no
        // enablement rows and keeps every app open.
        $this->assertSame(SuiteApps::slugs(), array_values($apps->filter(
            fn (array $row): bool => $row['open'],
        )->pluck('key')->all()));

        $this->assertSame([], $apps->firstWhere('key', SuiteApps::BOOKS)['settings_schema']);
    }

    public function test_turning_a_door_on_needs_the_manage_floor_of_that_app(): void
    {
        $agent = User::factory()->create();

        SuiteMember::query()->create([
            'workspace_id' => $this->workspace->id,
            'user_id' => $agent->id,
            'role' => SuiteMember::ROLE_AGENT,
            'status' => SuiteMember::STATUS_ACTIVE,
        ]);

        Sanctum::actingAs($agent);

        $this->patchJson('/api/v1/suite/settings/'.SuiteApps::CRM, [
            'settings' => ['web_to_lead' => true],
        ])->assertForbidden();

        $this->assertFalse(SuitePortal::isOpen($this->workspace, SuiteApps::CRM));
    }

    public function test_every_app_in_the_suite_has_a_declared_settings_vocabulary(): void
    {
        // An app may honestly have nothing to set here, but it must say so: a
        // missing entry would let arbitrary JSON into the bag unnoticed.
        foreach (SuiteApps::slugs() as $app) {
            $this->assertArrayHasKey($app, SuiteSettings::SCHEMA);
        }
    }
}
