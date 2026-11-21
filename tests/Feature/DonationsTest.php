<?php

namespace Tests\Feature;

use App\Modules\Donations\Models\Donation;
use App\Modules\Donations\Models\DonationCampaign;
use App\Modules\Donations\Models\DonationCampaignUpdate;
use App\Modules\Memberships\Models\LoyaltyAccount;
use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DonationsTest extends TestCase
{
    use RefreshDatabase;

    private function campaign(array $attributes = []): DonationCampaign
    {
        return DonationCampaign::query()->create(array_merge([
            'title' => 'Clean water',
            'slug' => 'clean-water-'.uniqid(),
            'organization' => 'Mingalar Foundation',
            'category' => DonationCampaign::CATEGORY_EDUCATION,
            'goal_amount' => 10000,
            'currency' => 'ATT',
            'is_active' => true,
        ], $attributes));
    }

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

    public function test_campaign_listing_hides_inactive_and_ended_campaigns_and_reports_progress(): void
    {
        $active = $this->campaign(['title' => 'Clean water', 'is_featured' => true]);

        $donor = User::factory()->create(['name' => 'Daw Hla']);
        Donation::query()->create([
            'donation_campaign_id' => $active->id,
            'user_id' => $donor->id,
            'amount' => 2500,
            'anonymous' => false,
            'status' => Donation::STATUS_COMPLETED,
        ]);
        Donation::query()->create([
            'donation_campaign_id' => $active->id,
            'user_id' => $donor->id,
            'amount' => 500,
            'anonymous' => true,
            'status' => Donation::STATUS_COMPLETED,
        ]);

        $this->campaign(['title' => 'Hidden', 'is_active' => false]);
        $this->campaign(['title' => 'Ended', 'ends_at' => now()->subDay()]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/donation-campaigns')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'Clean water')
            ->assertJsonPath('data.0.raised_amount', 3000)
            ->assertJsonPath('data.0.donor_count', 2)
            ->assertJsonPath('data.0.progress_percent', 30)
            ->assertJsonPath('data.0.is_open', true);
    }

    public function test_campaign_detail_exposes_recent_named_donors_only(): void
    {
        $campaign = $this->campaign();
        $named = User::factory()->create(['name' => 'Ko Aung']);
        $anonymous = User::factory()->create(['name' => 'Hidden Donor']);

        Donation::query()->create([
            'donation_campaign_id' => $campaign->id,
            'user_id' => $named->id,
            'amount' => 1000,
            'message' => 'Good luck',
            'anonymous' => false,
            'status' => Donation::STATUS_COMPLETED,
        ]);
        Donation::query()->create([
            'donation_campaign_id' => $campaign->id,
            'user_id' => $anonymous->id,
            'amount' => 2000,
            'anonymous' => true,
            'status' => Donation::STATUS_COMPLETED,
        ]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/donation-campaigns/'.$campaign->id)
            ->assertOk()
            ->assertJsonPath('data.raised_amount', 3000)
            ->assertJsonCount(1, 'data.recent_donors')
            ->assertJsonPath('data.recent_donors.0.name', 'Ko Aung')
            ->assertJsonPath('data.recent_donors.0.message', 'Good luck');
    }

    public function test_donating_debits_the_wallet_and_posts_a_balanced_ledger_entry(): void
    {
        $user = User::factory()->create();
        $this->fund($user, 10000);
        $campaign = $this->campaign();
        $wallets = app(WalletService::class);

        Sanctum::actingAs($user);

        $this->postJson('/api/v1/donations', [
            'donation_campaign_id' => $campaign->id,
            'amount' => 3000,
            'message' => 'For the children',
            'anonymous' => true,
        ])
            ->assertCreated()
            ->assertJsonPath('data.donation.amount', 3000)
            ->assertJsonPath('data.donation.anonymous', true)
            ->assertJsonPath('data.donation.donor_name', null)
            ->assertJsonPath('data.campaign.raised_amount', 3000)
            ->assertJsonPath('data.campaign.donor_count', 1)
            ->assertJsonPath('data.wallet.balance', 7000);

        $this->assertSame(1, Donation::query()->count());
        $this->assertSame(3000, (int) WalletTransaction::query()
            ->where('reason', WalletTransaction::REASON_DONATION)
            ->where('type', WalletTransaction::TYPE_DEBIT)
            ->sum('amount'));
        $this->assertSame(3000, (int) $wallets->system(WalletService::ACCOUNT_DONATIONS)->balance);
        $this->assertSame(0, (int) Wallet::query()->sum('balance'));
    }

    public function test_donations_reject_invalid_amounts_closed_campaigns_and_low_balances(): void
    {
        $user = User::factory()->create();
        $this->fund($user, 1000);
        $campaign = $this->campaign();
        $closed = $this->campaign(['ends_at' => now()->subHour()]);

        Sanctum::actingAs($user);

        $this->postJson('/api/v1/donations', [
            'donation_campaign_id' => $campaign->id,
            'amount' => 100,
        ])->assertUnprocessable()->assertJsonPath('error.code', 'validation_error');

        $this->postJson('/api/v1/donations', [
            'donation_campaign_id' => $closed->id,
            'amount' => 500,
        ])->assertUnprocessable();

        $this->postJson('/api/v1/donations', [
            'donation_campaign_id' => $campaign->id,
            'amount' => 5000,
        ])->assertUnprocessable();

        $this->assertSame(0, Donation::query()->count());
    }

    public function test_my_donations_are_listed_with_campaign_context(): void
    {
        $user = User::factory()->create();
        $campaign = $this->campaign(['title' => 'Green Yangon']);

        Donation::query()->create([
            'donation_campaign_id' => $campaign->id,
            'user_id' => $user->id,
            'amount' => 750,
            'anonymous' => false,
            'status' => Donation::STATUS_COMPLETED,
        ]);

        Sanctum::actingAs($user);

        $this->getJson('/api/v1/donations')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.amount', 750)
            ->assertJsonPath('data.0.is_mine', true)
            ->assertJsonPath('data.0.campaign.title', 'Green Yangon');
    }

    public function test_donation_endpoints_require_authentication(): void
    {
        $this->getJson('/api/v1/donations')->assertUnauthorized();
        $this->postJson('/api/v1/donations', [])->assertUnauthorized();
        $this->getJson('/api/v1/donation-recurring')->assertUnauthorized();
    }

    public function test_campaigns_are_browsable_without_authentication(): void
    {
        $campaign = $this->campaign(['title' => 'Open Library', 'goal_amount' => 1000]);

        Donation::query()->create([
            'donation_campaign_id' => $campaign->id,
            'user_id' => User::factory()->create()->id,
            'amount' => 400,
            'anonymous' => false,
            'status' => Donation::STATUS_COMPLETED,
        ]);

        $this->getJson('/api/v1/donation-campaigns')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $campaign->id)
            ->assertJsonPath('data.0.is_open', true);

        $this->getJson('/api/v1/donation-campaigns/'.$campaign->id)
            ->assertOk()
            ->assertJsonPath('data.id', $campaign->id)
            ->assertJsonPath('data.raised_amount', 400);

        $this->getJson('/api/v1/donation-campaigns/'.$campaign->id.'/updates')->assertOk();

        $this->getJson('/api/v1/donation-campaigns/'.$campaign->id.'/leaderboard')
            ->assertOk()
            ->assertJsonPath('data.0.is_mine', false);
    }

    public function test_campaign_listing_supports_search_featured_progress_sort_and_cursor(): void
    {
        $quiet = $this->campaign(['title' => 'Alpha Water', 'goal_amount' => 1000]);
        $funded = $this->campaign(['title' => 'Beta School', 'goal_amount' => 1000, 'is_featured' => true]);

        $donor = User::factory()->create();

        Donation::query()->create([
            'donation_campaign_id' => $quiet->id,
            'user_id' => $donor->id,
            'amount' => 900,
            'status' => Donation::STATUS_COMPLETED,
            'anonymous' => false,
        ]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/donation-campaigns?q=Beta')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $funded->id);

        $this->getJson('/api/v1/donation-campaigns?featured=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'Beta School');

        $this->getJson('/api/v1/donation-campaigns?sort=progress&limit=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $quiet->id)
            ->assertJsonStructure(['meta' => ['next_before_id']]);

        $this->getJson('/api/v1/donation-campaigns?before_id='.$funded->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $quiet->id);
    }

    public function test_campaign_updates_and_leaderboard_expose_only_published_and_named_records(): void
    {
        $campaign = $this->campaign();
        $top = User::factory()->create(['name' => 'Top Donor']);
        $runnerUp = User::factory()->create(['name' => 'Runner Up']);

        DonationCampaignUpdate::query()->create([
            'donation_campaign_id' => $campaign->id,
            'title' => 'Published update',
            'body' => 'Water tanks installed.',
            'published_at' => now()->subHour(),
        ]);
        DonationCampaignUpdate::query()->create([
            'donation_campaign_id' => $campaign->id,
            'title' => 'Draft update',
            'published_at' => null,
        ]);
        DonationCampaignUpdate::query()->create([
            'donation_campaign_id' => $campaign->id,
            'title' => 'Future update',
            'published_at' => now()->addDay(),
        ]);

        Donation::query()->create([
            'donation_campaign_id' => $campaign->id,
            'user_id' => $top->id,
            'amount' => 900,
            'status' => Donation::STATUS_COMPLETED,
            'anonymous' => false,
        ]);
        Donation::query()->create([
            'donation_campaign_id' => $campaign->id,
            'user_id' => $runnerUp->id,
            'amount' => 300,
            'status' => Donation::STATUS_COMPLETED,
            'anonymous' => false,
        ]);
        Donation::query()->create([
            'donation_campaign_id' => $campaign->id,
            'user_id' => User::factory()->create()->id,
            'amount' => 5000,
            'status' => Donation::STATUS_COMPLETED,
            'anonymous' => true,
        ]);
        Donation::query()->create([
            'donation_campaign_id' => $campaign->id,
            'user_id' => $top->id,
            'amount' => 7000,
            'status' => Donation::STATUS_REFUNDED,
            'anonymous' => false,
        ]);

        Sanctum::actingAs($runnerUp);

        $this->getJson('/api/v1/donation-campaigns/'.$campaign->id.'/updates')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'Published update');

        $this->getJson('/api/v1/donation-campaigns/'.$campaign->id.'/leaderboard')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.name', 'Top Donor')
            ->assertJsonPath('data.0.amount', 900)
            ->assertJsonPath('data.0.rank', 1)
            ->assertJsonPath('data.1.name', 'Runner Up')
            ->assertJsonPath('data.1.is_mine', true);
    }

    public function test_donation_receipt_is_visible_only_to_its_owner(): void
    {
        $owner = User::factory()->create();
        $this->fund($owner, 2000);
        $campaign = $this->campaign();

        Sanctum::actingAs($owner);

        $donationId = (int) $this->postJson('/api/v1/donations', [
            'donation_campaign_id' => $campaign->id,
            'amount' => 1000,
        ])->assertCreated()->json('data.donation.id');

        $donation = Donation::query()->findOrFail($donationId);

        $this->assertNotNull($donation->reference);
        $this->assertStringStartsWith(config('atutu.donations.receipt_prefix', 'DON').'-', $donation->reference);

        $this->getJson('/api/v1/donations/'.$donationId)
            ->assertOk()
            ->assertJsonPath('data.reference', $donation->reference)
            ->assertJsonPath('data.is_mine', true);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/donations/'.$donationId)->assertNotFound();
    }

    public function test_admin_refund_restores_wallet_balance_and_reverses_loyalty(): void
    {
        $donor = User::factory()->create();
        $this->fund($donor, 5000);
        $campaign = $this->campaign();
        $wallets = app(WalletService::class);

        Sanctum::actingAs($donor);

        $donationId = (int) $this->postJson('/api/v1/donations', [
            'donation_campaign_id' => $campaign->id,
            'amount' => 3000,
        ])->assertCreated()->json('data.donation.id');

        $this->assertSame(3, (int) LoyaltyAccount::query()->where('user_id', $donor->id)->value('points_balance'));

        Sanctum::actingAs(User::factory()->admin()->create());

        $this->postJson('/api/v1/admin/donations/'.$donationId.'/refund', [
            'reason' => 'Duplicate charge',
        ])
            ->assertOk()
            ->assertJsonPath('data.donation.status', Donation::STATUS_REFUNDED)
            ->assertJsonPath('data.donation.refund_reason', 'Duplicate charge');

        $donation = Donation::query()->findOrFail($donationId);

        $this->assertTrue($donation->isRefunded());
        $this->assertSame(5000, (int) Wallet::query()
            ->where('user_id', $donor->id)
            ->value('balance'));
        $this->assertSame(0, (int) $wallets->system(WalletService::ACCOUNT_DONATIONS)->balance);
        $this->assertSame(0, (int) Wallet::query()->sum('balance'));

        $account = LoyaltyAccount::query()->where('user_id', $donor->id)->firstOrFail();

        $this->assertSame(0, (int) $account->points_balance);
        $this->assertSame(0, (int) $account->lifetime_spend);

        $this->assertTrue(UserNotification::query()
            ->where('user_id', $donor->id)
            ->where('type', 'donation.refunded')
            ->exists());

        $this->postJson('/api/v1/admin/donations/'.$donationId.'/refund')
            ->assertUnprocessable();
    }

    public function test_milestone_notifications_fire_once_per_threshold(): void
    {
        $donor = User::factory()->create();
        $this->fund($donor, 4000);
        $campaign = $this->campaign(['goal_amount' => 2000]);

        Sanctum::actingAs($donor);

        $this->postJson('/api/v1/donations', [
            'donation_campaign_id' => $campaign->id,
            'amount' => 1000,
        ])->assertCreated();

        $this->assertSame(1, UserNotification::query()
            ->where('user_id', $donor->id)
            ->where('type', 'donation.milestone')
            ->count());

        $this->postJson('/api/v1/donations', [
            'donation_campaign_id' => $campaign->id,
            'amount' => 1000,
        ])->assertCreated();

        $this->assertSame(1, UserNotification::query()
            ->where('user_id', $donor->id)
            ->where('type', 'donation.goal_reached')
            ->count());

        $this->postJson('/api/v1/donations', [
            'donation_campaign_id' => $campaign->id,
            'amount' => 500,
        ])->assertCreated();

        $this->assertSame(1, UserNotification::query()
            ->where('user_id', $donor->id)
            ->where('type', 'donation.goal_reached')
            ->count());
        $this->assertSame(1, UserNotification::query()
            ->where('user_id', $donor->id)
            ->where('type', 'donation.milestone')
            ->count());
    }

    public function test_donations_reject_a_campaign_in_another_currency(): void
    {
        $donor = User::factory()->create();
        $this->fund($donor, 2000);
        $campaign = $this->campaign(['currency' => 'USD']);

        Sanctum::actingAs($donor);

        $this->postJson('/api/v1/donations', [
            'donation_campaign_id' => $campaign->id,
            'amount' => 1000,
        ])->assertUnprocessable();

        $this->assertSame(0, Donation::query()->count());
    }
}
