<?php

namespace Tests\Feature;

use App\Modules\Donations\Models\Donation;
use App\Modules\Donations\Models\DonationCampaign;
use App\Modules\Donations\Models\DonationRecurringPlan;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DonationAdminApiTest extends TestCase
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

    public function test_admin_donation_endpoints_reject_regular_users(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/admin/donations/metrics')->assertForbidden();
        $this->getJson('/api/v1/admin/donations/campaigns')->assertForbidden();
        $this->postJson('/api/v1/admin/donations/campaigns', [
            'title' => 'Nope',
            'organization' => 'Nope',
        ])->assertForbidden();
    }

    public function test_admins_can_create_update_and_move_campaigns_through_their_lifecycle(): void
    {
        $admin = User::factory()->admin()->create();
        Sanctum::actingAs($admin);

        $campaignId = (int) $this->postJson('/api/v1/admin/donations/campaigns', [
            'title' => 'School library',
            'organization' => 'Atutu Foundation',
            'category' => DonationCampaign::CATEGORY_EDUCATION,
            'goal_amount' => 20000,
            'currency' => 'att',
            'ends_at' => now()->addMonth()->toIso8601String(),
        ])
            ->assertCreated()
            ->assertJsonPath('data.campaign.title', 'School library')
            ->assertJsonPath('data.campaign.currency', 'ATT')
            ->assertJsonPath('data.campaign.state', DonationCampaign::STATE_ACTIVE)
            ->json('data.campaign.id');

        $this->patchJson('/api/v1/admin/donations/campaigns/'.$campaignId, [
            'title' => 'School library v2',
            'goal_amount' => 25000,
            'is_featured' => true,
        ])
            ->assertOk()
            ->assertJsonPath('data.campaign.title', 'School library v2')
            ->assertJsonPath('data.campaign.goal_amount', 25000)
            ->assertJsonPath('data.campaign.is_featured', true);

        $this->postJson('/api/v1/admin/donations/campaigns/'.$campaignId.'/status', [
            'action' => 'pause',
        ])
            ->assertOk()
            ->assertJsonPath('data.campaign.state', DonationCampaign::STATE_PAUSED);

        $this->postJson('/api/v1/admin/donations/campaigns/'.$campaignId.'/status', [
            'action' => 'resume',
        ])
            ->assertOk()
            ->assertJsonPath('data.campaign.state', DonationCampaign::STATE_ACTIVE);

        $campaign = DonationCampaign::query()->findOrFail($campaignId);
        $user = User::factory()->create();

        $plan = DonationRecurringPlan::query()->create([
            'user_id' => $user->id,
            'donation_campaign_id' => $campaign->id,
            'amount' => 1000,
            'currency' => 'ATT',
            'frequency' => DonationRecurringPlan::FREQUENCY_MONTHLY,
            'status' => DonationRecurringPlan::STATUS_ACTIVE,
            'next_run_at' => now()->addDay(),
        ]);

        $this->postJson('/api/v1/admin/donations/campaigns/'.$campaignId.'/status', [
            'action' => 'close',
        ])
            ->assertOk()
            ->assertJsonPath('data.campaign.state', DonationCampaign::STATE_CLOSED)
            ->assertJsonPath('data.campaign.is_open', false);

        $this->assertSame(
            DonationRecurringPlan::STATUS_PAUSED,
            $plan->fresh()->status,
        );

        $this->postJson('/api/v1/admin/donations/campaigns/'.$campaignId.'/status', [
            'action' => 'reopen',
        ])
            ->assertOk()
            ->assertJsonPath('data.campaign.state', DonationCampaign::STATE_ACTIVE);
    }

    public function test_admins_can_publish_and_delete_campaign_updates(): void
    {
        $campaign = $this->campaign();
        Sanctum::actingAs(User::factory()->admin()->create());

        $updateId = (int) $this->postJson('/api/v1/admin/donations/campaigns/'.$campaign->id.'/updates', [
            'title' => 'Water tanks installed',
            'body' => 'Three villages now have clean water.',
        ])
            ->assertCreated()
            ->assertJsonPath('data.update.title', 'Water tanks installed')
            ->json('data.update.id');

        $this->deleteJson('/api/v1/admin/donations/updates/'.$updateId)->assertNoContent();

        $this->assertSame(0, $campaign->updates()->count());
    }

    public function test_metrics_list_export_and_recurring_surfaces_report_donation_activity(): void
    {
        $admin = User::factory()->admin()->create();
        $campaign = $this->campaign(['goal_amount' => 1000]);
        $donor = User::factory()->create(['name' => 'Daw Hla']);

        Donation::query()->create([
            'donation_campaign_id' => $campaign->id,
            'user_id' => $donor->id,
            'amount' => 1200,
            'currency' => 'ATT',
            'status' => Donation::STATUS_COMPLETED,
            'anonymous' => false,
        ]);
        Donation::query()->create([
            'donation_campaign_id' => $campaign->id,
            'user_id' => $donor->id,
            'amount' => 300,
            'currency' => 'ATT',
            'status' => Donation::STATUS_REFUNDED,
            'anonymous' => false,
            'refunded_at' => now(),
            'refund_reason' => 'Duplicate',
        ]);

        DonationRecurringPlan::query()->create([
            'user_id' => $donor->id,
            'donation_campaign_id' => $campaign->id,
            'amount' => 500,
            'currency' => 'ATT',
            'frequency' => DonationRecurringPlan::FREQUENCY_WEEKLY,
            'status' => DonationRecurringPlan::STATUS_ACTIVE,
            'next_run_at' => now()->addWeek(),
        ]);

        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/admin/donations/metrics')
            ->assertOk()
            ->assertJsonPath('data.donations.raised', 1200)
            ->assertJsonPath('data.donations.refunded_amount', 300)
            ->assertJsonPath('data.recurring.active', 1)
            ->assertJsonPath('data.campaigns.goal_reached', 0)
            ->assertJsonCount(14, 'data.series');

        $this->getJson('/api/v1/admin/donations?status=completed')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.donor.name', 'Daw Hla');

        $this->getJson('/api/v1/admin/donations/recurring?status=active')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.campaign.id', $campaign->id);

        $this->get('/api/v1/admin/donations/export')
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');
    }
}
