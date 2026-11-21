<?php

namespace Tests\Feature;

use App\Modules\Ads\Models\AdCampaign;
use App\Modules\Ads\Services\AdService;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminAdsTest extends TestCase
{
    use RefreshDatabase;

    private function campaign(User $advertiser, int $budget = 5000): AdCampaign
    {
        app(WalletService::class)->credit(
            $advertiser,
            $budget,
            WalletTransaction::REASON_TOPUP,
            null,
            'Top up',
        );

        return app(AdService::class)->create($advertiser, [
            'headline' => 'Mini Apps banner',
            'tagline' => 'Open 6am to 9pm',
            'link_url' => 'https://example.com/tea-house',
            'target_location' => 'Yangon',
            'target_audience' => 'everyone',
            'budget' => $budget,
            'duration_days' => 7,
        ]);
    }

    public function test_ad_console_exposes_section_tabs(): void
    {
        $admin = User::factory()->admin()->create();
        $advertiser = User::factory()->create(['name' => 'Mya Advertiser']);
        $campaign = $this->campaign($advertiser);

        $this->actingAs($admin);

        $this->get(route('admin.ads.index'))
            ->assertOk()
            ->assertSeeInOrder(['Overview', 'Campaigns', 'Review queue', 'Advertisers', 'Placements', 'Viewers', 'Reports']);

        $this->get(route('admin.ads.campaigns'))
            ->assertOk()
            ->assertSee('Mini Apps banner')
            ->assertSee('Mya Advertiser');

        $this->get(route('admin.ads.advertisers'))
            ->assertOk()
            ->assertSee('Mya Advertiser')
            ->assertSee('Highest spend');

        $this->get(route('admin.ads.placements'))
            ->assertOk()
            ->assertSee('Rate card')
            ->assertSee('Mini Apps');

        $this->get(route('admin.ads.viewers'))
            ->assertOk()
            ->assertSee('Unique viewers');

        $this->get(route('admin.ads.reports'))
            ->assertOk()
            ->assertSee('Daily breakdown');

        $this->get(route('admin.ads.show', $campaign))
            ->assertOk()
            ->assertSee('Review queue');
    }

    public function test_admins_can_browse_campaigns_with_delivery_stats(): void
    {
        $admin = User::factory()->admin()->create();
        $advertiser = User::factory()->create(['name' => 'Mya Advertiser']);
        $this->campaign($advertiser);

        $this->actingAs($admin);

        $this->get(route('admin.ads.index'))
            ->assertOk()
            ->assertSee('Mini Apps banner')
            ->assertSee('Mya Advertiser')
            ->assertSee('Advertise');
    }

    public function test_admins_can_cancel_a_campaign_and_refund_the_unspent_budget(): void
    {
        $admin = User::factory()->admin()->create();
        $advertiser = User::factory()->create();
        $campaign = $this->campaign($advertiser);

        $this->actingAs($admin);

        $this->post(route('admin.ads.cancel', $campaign))->assertRedirect();

        $this->assertSame(AdCampaign::STATUS_CANCELLED, $campaign->fresh()->status);
        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $advertiser->id,
            'reason' => WalletTransaction::REASON_AD_REFUND,
            'amount' => 5000,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'admin.ad_cancelled',
            'subject_id' => $campaign->id,
        ]);
    }

    public function test_admins_can_approve_pending_campaigns(): void
    {
        config(['atutu.ads.require_review' => true]);

        $admin = User::factory()->admin()->create();
        $advertiser = User::factory()->create();
        $campaign = $this->campaign($advertiser);

        $this->assertSame(AdCampaign::STATUS_PENDING, $campaign->status);

        $this->actingAs($admin);

        $this->get(route('admin.ads.index'))
            ->assertOk()
            ->assertSee('Mini Apps banner')
            ->assertSee('Awaiting review');

        $this->post(route('admin.ads.approve', $campaign))->assertRedirect();

        $campaign->refresh();
        $this->assertSame(AdCampaign::STATUS_ACTIVE, $campaign->status);
        $this->assertSame($admin->id, $campaign->reviewed_by);
        $this->assertNotNull($campaign->reviewed_at);
        $this->assertNotNull($campaign->starts_at);
        $this->assertTrue($campaign->ends_at->greaterThan(now()->addDays(6)));

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'admin.ad_approved',
            'subject_id' => $campaign->id,
        ]);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $advertiser->id,
            'type' => 'ad.approved',
        ]);
    }

    public function test_rejecting_a_pending_campaign_refunds_the_budget(): void
    {
        config(['atutu.ads.require_review' => true]);

        $admin = User::factory()->admin()->create();
        $advertiser = User::factory()->create();
        $campaign = $this->campaign($advertiser);

        $this->actingAs($admin);

        $this->post(route('admin.ads.reject', $campaign), [])
            ->assertSessionHasErrors('reason');

        $this->post(route('admin.ads.reject', $campaign), [
            'reason' => 'Misleading health claim',
        ])->assertRedirect();

        $campaign->refresh();
        $this->assertSame(AdCampaign::STATUS_REJECTED, $campaign->status);
        $this->assertSame('Misleading health claim', $campaign->review_note);
        $this->assertSame($admin->id, $campaign->reviewed_by);

        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $advertiser->id,
            'reason' => WalletTransaction::REASON_AD_REFUND,
            'amount' => 5000,
        ]);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $advertiser->id,
            'type' => 'ad.rejected',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'admin.ad_rejected',
            'subject_id' => $campaign->id,
        ]);
    }

    public function test_admins_can_pause_and_resume_a_campaign(): void
    {
        $admin = User::factory()->admin()->create();
        $advertiser = User::factory()->create();
        $campaign = $this->campaign($advertiser);

        $this->actingAs($admin);

        $this->post(route('admin.ads.pause', $campaign))->assertRedirect();

        $campaign->refresh();
        $this->assertSame(AdCampaign::STATUS_PAUSED, $campaign->status);
        $this->assertNotNull($campaign->paused_at);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'admin.ad_paused',
            'subject_id' => $campaign->id,
        ]);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $advertiser->id,
            'type' => 'ad.paused',
        ]);

        $this->post(route('admin.ads.resume', $campaign))->assertRedirect();

        $campaign->refresh();
        $this->assertSame(AdCampaign::STATUS_ACTIVE, $campaign->status);
        $this->assertNull($campaign->paused_at);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'admin.ad_resumed',
            'subject_id' => $campaign->id,
        ]);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $advertiser->id,
            'type' => 'ad.resumed',
        ]);
    }

    public function test_non_admins_cannot_open_the_ad_console(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get(route('admin.ads.index'))->assertForbidden();
    }
}
