<?php

namespace Tests\Feature;

use App\Modules\Ads\Models\AdCampaign;
use App\Modules\Ads\Services\AdService;
use App\Modules\Devices\Models\Device;
use App\Modules\Memberships\Models\LoyaltyAccount;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdsTest extends TestCase
{
    use RefreshDatabase;

    private function fund(User $user, int $amount): void
    {
        app(WalletService::class)->credit(
            $user,
            $amount,
            WalletTransaction::REASON_TOPUP,
            null,
            'Top up',
        );
    }

    private function buyAd(User $advertiser, array $overrides = []): AdCampaign
    {
        $budget = (int) ($overrides['budget'] ?? 5000);
        $this->fund($advertiser, $budget);

        Sanctum::actingAs($advertiser);

        $response = $this->postJson('/api/v1/ads', array_merge([
            'headline' => 'Fresh mohinga daily',
            'tagline' => 'Open 6am to 9pm',
            'link_url' => 'https://example.com/tea-house',
            'target_audience' => 'everyone',
            'budget' => $budget,
            'duration_days' => 7,
        ], $overrides));

        $response->assertCreated();

        return AdCampaign::query()->findOrFail($response->json('data.ad.id'));
    }

    public function test_options_and_quote_calculate_pricing_for_the_300x30_slot(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/ads/options')
            ->assertOk()
            ->assertJsonPath('data.size', '300x30')
            ->assertJsonPath('data.slot', 'mini_apps')
            ->assertJsonPath('data.base_cpm', 5000)
            ->assertJsonPath('data.min_budget', 5000);

        $this->getJson('/api/v1/ads/quote?budget=5000&location=Yangon&audience=engaged')
            ->assertOk()
            ->assertJsonPath('data.cpm', 9800)
            ->assertJsonPath('data.estimated_impressions', 510)
            ->assertJsonPath('data.estimated_reach', 204);
    }

    public function test_buying_an_ad_prepays_the_budget_from_the_wallet(): void
    {
        $advertiser = User::factory()->create();
        $this->fund($advertiser, 10000);

        Sanctum::actingAs($advertiser);

        $this->postJson('/api/v1/ads', [
            'headline' => 'Fresh mohinga daily',
            'link_url' => 'https://example.com/tea-house',
            'target_audience' => 'everyone',
            'budget' => 5000,
            'duration_days' => 7,
        ])
            ->assertCreated()
            ->assertJsonPath('data.ad.status', AdCampaign::STATUS_ACTIVE)
            ->assertJsonPath('data.ad.budget', 5000)
            ->assertJsonPath('data.ad.spent', 0)
            ->assertJsonPath('data.wallet.balance', 5000);

        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $advertiser->id,
            'reason' => WalletTransaction::REASON_AD_PURCHASE,
            'amount' => 5000,
        ]);
    }

    public function test_buying_an_ad_with_an_insufficient_wallet_is_rejected(): void
    {
        $advertiser = User::factory()->create();
        $this->fund($advertiser, 1000);

        Sanctum::actingAs($advertiser);

        $this->postJson('/api/v1/ads', [
            'headline' => 'Too cheap',
            'link_url' => 'https://example.com/tea-house',
            'target_audience' => 'everyone',
            'budget' => 5000,
            'duration_days' => 7,
        ])->assertUnprocessable();

        $this->assertDatabaseCount('ad_campaigns', 0);
    }

    public function test_serving_counts_one_impression_and_one_reach_per_viewer(): void
    {
        Cache::flush();

        $advertiser = User::factory()->create();
        $ad = $this->buyAd($advertiser);
        $viewer = User::factory()->create(['location' => 'Downtown Yangon']);

        Sanctum::actingAs($viewer);

        $this->getJson('/api/v1/ads/serve')
            ->assertOk()
            ->assertJsonPath('data.ad.headline', 'Fresh mohinga daily')
            ->assertJsonPath('data.ad.size', '300x30');

        $ad->refresh();
        $this->assertSame(1, $ad->impressions_count);
        $this->assertSame(1, $ad->reach_count);
        $this->assertSame(5, $ad->spent);

        // The frequency cap suppresses duplicate impressions from the same viewer.
        $this->getJson('/api/v1/ads/serve')->assertOk();

        $ad->refresh();
        $this->assertSame(1, $ad->impressions_count);
        $this->assertSame(1, $ad->reach_count);

        Cache::flush();

        $this->getJson('/api/v1/ads/serve')->assertOk();

        $ad->refresh();
        $this->assertSame(2, $ad->impressions_count);
        $this->assertSame(1, $ad->reach_count);
    }

    public function test_location_targeting_only_serves_matching_viewers(): void
    {
        Cache::flush();

        $advertiser = User::factory()->create();
        $this->buyAd($advertiser, ['target_location' => 'Yangon']);

        $mandalay = User::factory()->create(['location' => 'Mandalay']);
        Sanctum::actingAs($mandalay);
        $this->getJson('/api/v1/ads/serve')->assertOk()->assertJsonPath('data.ad', null);

        $yangon = User::factory()->create(['location' => 'Downtown Yangon']);
        Sanctum::actingAs($yangon);
        $this->getJson('/api/v1/ads/serve')->assertOk()->assertJsonPath('data.ad.headline', 'Fresh mohinga daily');

        $unknown = User::factory()->create(['location' => null]);
        Sanctum::actingAs($unknown);
        $this->getJson('/api/v1/ads/serve')->assertOk()->assertJsonPath('data.ad', null);
    }

    public function test_city_targeting_prefers_the_structured_location(): void
    {
        Cache::flush();

        $advertiser = User::factory()->create();
        $this->buyAd($advertiser, ['target_location' => 'Yangon']);

        $staleText = User::factory()->create([
            'location' => 'Downtown Yangon',
            'location_city' => 'Mandalay',
        ]);
        Sanctum::actingAs($staleText);
        $this->getJson('/api/v1/ads/serve')->assertOk()->assertJsonPath('data.ad', null);

        $structured = User::factory()->create([
            'location' => null,
            'location_city' => 'Yangon',
        ]);
        Sanctum::actingAs($structured);
        $this->getJson('/api/v1/ads/serve')
            ->assertOk()
            ->assertJsonPath('data.ad.headline', 'Fresh mohinga daily');
    }

    public function test_active_audience_targeting_uses_recent_activity(): void
    {
        Cache::flush();

        $advertiser = User::factory()->create();
        $this->buyAd($advertiser, ['target_audience' => 'active']);

        $dormant = User::factory()->create();
        Sanctum::actingAs($dormant);
        $this->getJson('/api/v1/ads/serve')->assertOk()->assertJsonPath('data.ad', null);

        $recent = User::factory()->create();
        Device::query()->create([
            'user_id' => $recent->id,
            'install_id' => 'install-'.$recent->id,
            'uninstall_secret' => 'secret-'.$recent->id,
            'platform' => 'android',
            'first_seen_at' => now()->subHour(),
            'last_seen_at' => now()->subMinute(),
        ]);
        Sanctum::actingAs($recent);
        $this->getJson('/api/v1/ads/serve')->assertOk()->assertJsonPath('data.ad.headline', 'Fresh mohinga daily');
    }

    public function test_clicks_are_counted_once_per_viewer(): void
    {
        Cache::flush();

        $advertiser = User::factory()->create();
        $ad = $this->buyAd($advertiser);
        $viewer = User::factory()->create();

        Sanctum::actingAs($viewer);
        $this->getJson('/api/v1/ads/serve')->assertOk();

        $this->postJson('/api/v1/ads/'.$ad->id.'/click')->assertOk();
        $this->postJson('/api/v1/ads/'.$ad->id.'/click')->assertOk();

        $ad->refresh();
        $this->assertSame(1, $ad->clicks_count);

        $stranger = User::factory()->create();
        Sanctum::actingAs($stranger);
        $this->postJson('/api/v1/ads/'.$ad->id.'/click')->assertUnprocessable();
    }

    public function test_cancelling_refunds_the_unspent_budget(): void
    {
        Cache::flush();

        $advertiser = User::factory()->create();
        $this->fund($advertiser, 10000);
        Sanctum::actingAs($advertiser);

        $created = $this->postJson('/api/v1/ads', [
            'headline' => 'Fresh mohinga daily',
            'link_url' => 'https://example.com/tea-house',
            'target_audience' => 'everyone',
            'budget' => 5000,
            'duration_days' => 7,
        ])->assertCreated();

        $adId = (int) $created->json('data.ad.id');
        $viewer = User::factory()->create();

        Sanctum::actingAs($viewer);
        $this->getJson('/api/v1/ads/serve')->assertOk();

        Sanctum::actingAs($advertiser);
        $this->postJson('/api/v1/ads/'.$adId.'/cancel')
            ->assertOk()
            ->assertJsonPath('data.ad.status', AdCampaign::STATUS_CANCELLED)
            ->assertJsonPath('data.wallet.balance', 9995);

        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $advertiser->id,
            'reason' => WalletTransaction::REASON_AD_REFUND,
            'amount' => 4995,
        ]);

        $this->postJson('/api/v1/ads/'.$adId.'/cancel')->assertUnprocessable();
    }

    public function test_pausing_stops_delivery_and_resuming_extends_the_end_date(): void
    {
        Cache::flush();

        $advertiser = User::factory()->create();
        $ad = $this->buyAd($advertiser);
        $originalEndsAt = $ad->ends_at;

        Sanctum::actingAs($advertiser);

        $this->postJson('/api/v1/ads/'.$ad->id.'/pause')
            ->assertOk()
            ->assertJsonPath('data.ad.status', AdCampaign::STATUS_PAUSED);

        $ad->refresh();
        $this->assertNotNull($ad->paused_at);

        $viewer = User::factory()->create();
        Sanctum::actingAs($viewer);
        $this->getJson('/api/v1/ads/serve')->assertOk()->assertJsonPath('data.ad', null);

        // Simulate two hours in the paused state so the extension is visible.
        $ad->forceFill(['paused_at' => now()->subHours(2)])->save();

        Sanctum::actingAs($advertiser);
        $this->postJson('/api/v1/ads/'.$ad->id.'/resume')
            ->assertOk()
            ->assertJsonPath('data.ad.status', AdCampaign::STATUS_ACTIVE);

        $ad->refresh();
        $this->assertNull($ad->paused_at);
        $this->assertTrue($ad->ends_at->greaterThanOrEqualTo($originalEndsAt->copy()->addMinutes(119)));
    }

    public function test_other_users_cannot_control_another_advertisers_campaign(): void
    {
        $advertiser = User::factory()->create();
        $ad = $this->buyAd($advertiser);

        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/v1/ads/'.$ad->id.'/pause')->assertNotFound();
        $this->postJson('/api/v1/ads/'.$ad->id.'/resume')->assertNotFound();
        $this->getJson('/api/v1/ads/'.$ad->id.'/stats')->assertNotFound();
    }

    public function test_the_open_campaign_limit_is_enforced(): void
    {
        $advertiser = User::factory()->create();

        foreach (range(1, 3) as $number) {
            $this->buyAd($advertiser, ['headline' => 'Campaign '.$number]);
        }

        $this->fund($advertiser, 5000);
        Sanctum::actingAs($advertiser);

        $response = $this->postJson('/api/v1/ads', [
            'headline' => 'One too many',
            'link_url' => 'https://example.com/tea-house',
            'target_audience' => 'everyone',
            'budget' => 5000,
            'duration_days' => 7,
        ])->assertUnprocessable();

        $this->assertArrayHasKey('campaign', (array) $response->json('error.details'));

        $this->assertDatabaseCount('ad_campaigns', 3);
    }

    public function test_quote_rejects_budgets_below_the_configured_minimum(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $response = $this->getJson('/api/v1/ads/quote?budget=1000&audience=everyone')
            ->assertUnprocessable();

        $this->assertArrayHasKey('budget', (array) $response->json('error.details'));
    }

    public function test_daily_metrics_back_the_campaign_stats_endpoint(): void
    {
        Cache::flush();

        $advertiser = User::factory()->create();
        $ad = $this->buyAd($advertiser);
        $viewer = User::factory()->create();

        Sanctum::actingAs($viewer);
        $this->getJson('/api/v1/ads/serve')->assertOk();
        $this->postJson('/api/v1/ads/'.$ad->id.'/click')->assertOk();

        $this->assertDatabaseHas('ad_daily_metrics', [
            'ad_campaign_id' => $ad->id,
            'day' => now()->toDateString(),
            'impressions' => 1,
            'reach' => 1,
            'clicks' => 1,
            'spend' => 5,
        ]);

        Sanctum::actingAs($advertiser);

        $response = $this->getJson('/api/v1/ads/'.$ad->id.'/stats?days=7')
            ->assertOk()
            ->assertJsonPath('data.totals.impressions', 1)
            ->assertJsonPath('data.totals.clicks', 1)
            ->assertJsonPath('data.totals.ctr', 100);

        $series = $response->json('data.series');
        $this->assertCount(7, $series);

        $today = $series[count($series) - 1];
        $this->assertSame(now()->toDateString(), $today['day']);
        $this->assertSame(1, $today['impressions']);
        $this->assertSame(1, $today['reach']);
        $this->assertSame(1, $today['clicks']);
        $this->assertSame(5, $today['spend']);
    }

    public function test_review_mode_holds_campaigns_until_an_admin_approves_them(): void
    {
        Cache::flush();
        config(['atutu.ads.require_review' => true]);

        $advertiser = User::factory()->create();
        $ad = $this->buyAd($advertiser);

        $this->assertSame(AdCampaign::STATUS_PENDING, $ad->status);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $advertiser->id,
            'type' => 'ad.submitted',
        ]);

        $viewer = User::factory()->create();
        Sanctum::actingAs($viewer);
        $this->getJson('/api/v1/ads/serve')->assertOk()->assertJsonPath('data.ad', null);

        app(AdService::class)->approve($ad, User::factory()->admin()->create());

        $this->assertSame(AdCampaign::STATUS_ACTIVE, $ad->fresh()->status);

        Sanctum::actingAs($viewer);
        $this->getJson('/api/v1/ads/serve')
            ->assertOk()
            ->assertJsonPath('data.ad.headline', 'Fresh mohinga daily');
    }

    public function test_campaigns_from_banned_advertisers_are_not_delivered(): void
    {
        Cache::flush();

        $advertiser = User::factory()->create();
        $this->buyAd($advertiser);
        $advertiser->forceFill(['banned_at' => now()])->save();

        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/v1/ads/serve')->assertOk()->assertJsonPath('data.ad', null);
    }

    public function test_ended_campaigns_settle_and_refund_when_the_owner_checks_them(): void
    {
        $advertiser = User::factory()->create();
        $this->fund($advertiser, 10000);
        Sanctum::actingAs($advertiser);

        $created = $this->postJson('/api/v1/ads', [
            'headline' => 'Fresh mohinga daily',
            'link_url' => 'https://example.com/tea-house',
            'target_audience' => 'everyone',
            'budget' => 5000,
            'duration_days' => 7,
        ])->assertCreated();

        $adId = (int) $created->json('data.ad.id');
        AdCampaign::query()->whereKey($adId)->update(['ends_at' => now()->subMinute()]);

        $this->getJson('/api/v1/ads/mine')
            ->assertOk()
            ->assertJsonPath('data.ads.0.status', AdCampaign::STATUS_COMPLETED)
            ->assertJsonPath('data.wallet.balance', 10000);
    }

    public function test_completed_campaigns_award_rewards_on_the_spent_budget(): void
    {
        $advertiser = User::factory()->create();
        $this->fund($advertiser, 10000);
        Sanctum::actingAs($advertiser);

        $created = $this->postJson('/api/v1/ads', [
            'headline' => 'Fresh mohinga daily',
            'link_url' => 'https://example.com/tea-house',
            'target_audience' => 'everyone',
            'budget' => 5000,
            'duration_days' => 7,
        ])->assertCreated();

        AdCampaign::query()->whereKey((int) $created->json('data.ad.id'))->update([
            'spent' => 2500,
            'ends_at' => now()->subMinute(),
        ]);

        $this->getJson('/api/v1/ads/mine')->assertOk();

        $loyalty = LoyaltyAccount::query()->where('user_id', $advertiser->id)->firstOrFail();
        $this->assertSame(2, (int) $loyalty->points_balance);
        $this->assertSame(2500, (int) $loyalty->lifetime_spend);
    }
}
