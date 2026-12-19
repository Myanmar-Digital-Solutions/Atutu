<?php

namespace Tests\Feature;

use App\Modules\Economy\Models\IncomeProfile;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminEconomyTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $member;

    private IncomeProfile $profile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
        $this->member = User::factory()->create([
            'name' => 'Daw Hla',
            'username' => 'dawhla',
        ]);

        $this->profile = IncomeProfile::query()->create([
            'user_id' => $this->member->id,
            'headline' => 'Tailor and small shop owner',
            'categories' => ['business', 'work'],
            'is_public' => true,
            'show_amounts' => true,
            'monthly_goal' => 400000,
            'currency' => 'ATT',
        ]);

        app(WalletService::class)->credit($this->member, 250000, WalletTransaction::REASON_VENDOR_SALE);
        app(WalletService::class)->credit($this->member, 120000, WalletTransaction::REASON_HIRE_EARNING);
    }

    public function test_admin_console_lists_profiles_with_platform_income_stats(): void
    {
        $this->actingAs($this->admin)
            ->get(route('admin.economy.index'))
            ->assertOk()
            ->assertSee('Income universe')
            ->assertSee('Daw Hla')
            ->assertSee('Income streams');

        $this->actingAs($this->admin)
            ->get(route('admin.economy.index', ['state' => 'public', 'amounts' => 'shown', 'goal' => 'set', 'q' => 'dawhla']))
            ->assertOk()
            ->assertSee('Daw Hla');

        $this->actingAs($this->admin)
            ->get(route('admin.economy.profiles.show', $this->profile))
            ->assertOk()
            ->assertSee('Tailor and small shop owner')
            ->assertSee('Business sales')
            ->assertSee('Work & HireMe');
    }

    public function test_admin_can_hide_and_republish_a_profile_and_its_amounts(): void
    {
        $this->actingAs($this->admin)
            ->post(route('admin.economy.profiles.visibility', $this->profile), ['is_public' => 0])
            ->assertRedirect();
        $this->assertFalse($this->profile->refresh()->is_public);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'admin.income_profile_visibility',
            'subject_id' => $this->profile->id,
        ]);

        $this->actingAs($this->admin)
            ->post(route('admin.economy.profiles.amounts', $this->profile), ['show_amounts' => 0])
            ->assertRedirect();
        $this->assertFalse($this->profile->refresh()->show_amounts);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'admin.income_profile_amounts',
            'subject_id' => $this->profile->id,
        ]);

        // Hiding the profile removes the member from the public leaderboard.
        $this->actingAs(User::factory()->create());
        $this->getJson('/api/v1/income/leaderboard?period=12m')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_admin_exports_profiles_and_income_streams(): void
    {
        $profiles = $this->actingAs($this->admin)
            ->get(route('admin.economy.export'))
            ->assertOk();
        $csv = $profiles->streamedContent();

        $this->assertStringContainsString('ID,Member,Username', $csv);
        $this->assertStringContainsString('Daw Hla', $csv);
        $this->assertStringContainsString('Tailor and small shop owner', $csv);
        $this->assertDatabaseHas('audit_logs', ['action' => 'admin.income_profiles_exported']);

        $streams = $this->actingAs($this->admin)
            ->get(route('admin.economy.earnings.export', ['period' => '12m']))
            ->assertOk();
        $streamCsv = $streams->streamedContent();

        $this->assertStringContainsString('Stream,Label,"Net income",Payouts,Share', $streamCsv);
        $this->assertStringContainsString('business,"Business sales",250000,1', $streamCsv);
        $this->assertStringContainsString('work,"Work & HireMe",120000,1', $streamCsv);
        $this->assertDatabaseHas('audit_logs', ['action' => 'admin.income_categories_exported']);
    }

    public function test_admin_economy_reports_award_and_legal_streams_without_system_revenue(): void
    {
        app(WalletService::class)->credit($this->member, 70000, WalletTransaction::REASON_AWARD_EARNING);
        app(WalletService::class)->credit($this->member, 30000, WalletTransaction::REASON_LEGAL_FEE_PAID);
        app(WalletService::class)->recordAwardRevenue(90000, null, 'System award revenue');

        $this->actingAs($this->admin)
            ->get(route('admin.economy.index'))
            ->assertOk()
            ->assertSee('Awards &amp; prizes', false)
            ->assertSee('Legal practice');

        $streams = $this->actingAs($this->admin)
            ->get(route('admin.economy.earnings.export', ['period' => '12m']))
            ->assertOk();
        $csv = $streams->streamedContent();

        $this->assertStringContainsString('awards,"Awards & prizes",70000,1', $csv);
        $this->assertStringContainsString('legal,"Legal practice",30000,1', $csv);
        $this->assertStringNotContainsString('160000', $csv);
        $this->assertStringNotContainsString('90000', $csv);
    }
}
