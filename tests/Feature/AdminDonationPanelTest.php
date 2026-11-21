<?php

namespace Tests\Feature;

use App\Modules\Donations\Models\Donation;
use App\Modules\Donations\Models\DonationCampaign;
use App\Modules\Donations\Models\DonationCampaignUpdate;
use App\Modules\Donations\Models\DonationRecurringPlan;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminDonationPanelTest extends TestCase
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

    public function test_donation_console_pages_render_with_filters_and_exports_stream(): void
    {
        $admin = User::factory()->admin()->create();
        $campaign = $this->campaign();
        $donor = User::factory()->create(['name' => 'Daw Hla']);

        Donation::query()->create([
            'donation_campaign_id' => $campaign->id,
            'user_id' => $donor->id,
            'amount' => 1500,
            'currency' => 'ATT',
            'status' => Donation::STATUS_COMPLETED,
            'anonymous' => false,
        ]);

        DonationCampaignUpdate::query()->create([
            'donation_campaign_id' => $campaign->id,
            'title' => 'Progress report',
            'published_at' => now(),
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

        $this->actingAs($admin);

        $this->get(route('admin.donations.index'))->assertOk();
        $this->get(route('admin.donations.index', [
            'q' => 'clean',
            'state' => 'active',
            'sort' => 'raised',
        ]))->assertOk();
        $this->get(route('admin.donations.show', $campaign))->assertOk();
        $this->get(route('admin.donations.show', [
            'campaign' => $campaign->id,
            'q' => 'Daw',
            'status' => 'completed',
        ]))->assertOk();

        $this->get(route('admin.donations.campaigns'))->assertOk();
        $this->get(route('admin.donations.records', ['campaign_id' => $campaign->id, 'status' => 'completed']))->assertOk();
        $this->get(route('admin.donations.recurring', ['status' => 'active']))->assertOk();
        $this->get(route('admin.donations.donors', ['q' => 'Daw']))->assertOk();
        $this->get(route('admin.donations.reports', [
            'from' => now()->subWeek()->toDateString(),
            'to' => now()->toDateString(),
        ]))->assertOk();

        $this->get(route('admin.donations.export'))->assertOk();
        $this->get(route('admin.donations.campaigns.export'))->assertOk();
    }

    public function test_admins_can_manage_campaigns_and_announcements_from_the_console(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $this->post(route('admin.donations.store'), [
            'title' => 'Mobile clinic',
            'organization' => 'Atutu Foundation',
            'category' => DonationCampaign::CATEGORY_HEALTH,
            'goal_amount' => 30000,
            'currency' => 'ATT',
            'is_active' => '1',
            'is_featured' => '0',
        ])->assertRedirect();

        $campaign = DonationCampaign::query()->where('title', 'Mobile clinic')->firstOrFail();

        $this->assertSame('mobile-clinic', $campaign->slug);
        $this->assertTrue($campaign->is_active);

        $this->put(route('admin.donations.update', $campaign), [
            'title' => 'Mobile clinic 2026',
            'slug' => $campaign->slug,
            'organization' => 'Atutu Foundation',
            'category' => DonationCampaign::CATEGORY_HEALTH,
            'goal_amount' => 35000,
            'currency' => 'ATT',
            'is_active' => '1',
            'is_featured' => '1',
        ])->assertRedirect();

        $campaign->refresh();

        $this->assertSame('Mobile clinic 2026', $campaign->title);
        $this->assertSame(35000, (int) $campaign->goal_amount);
        $this->assertTrue($campaign->is_featured);

        $this->post(route('admin.donations.status', $campaign), ['action' => 'close'])
            ->assertRedirect();

        $this->assertNotNull($campaign->fresh()->closed_at);

        $this->post(route('admin.donations.updates.store', $campaign), [
            'title' => 'Clinic opened',
            'body' => 'We served 200 patients.',
        ])->assertRedirect();

        $update = $campaign->updates()->firstOrFail();

        $this->assertSame('Clinic opened', $update->title);

        $this->delete(route('admin.donations.updates.destroy', $update))->assertRedirect();

        $this->assertSame(0, $campaign->updates()->count());
    }

    public function test_refunds_and_recurring_controls_work_from_the_console(): void
    {
        $admin = User::factory()->admin()->create();
        $campaign = $this->campaign();
        $donor = User::factory()->create();

        $donation = Donation::query()->create([
            'donation_campaign_id' => $campaign->id,
            'user_id' => $donor->id,
            'amount' => 1000,
            'currency' => 'ATT',
            'status' => Donation::STATUS_COMPLETED,
            'anonymous' => false,
        ]);

        $plan = DonationRecurringPlan::query()->create([
            'user_id' => $donor->id,
            'donation_campaign_id' => $campaign->id,
            'amount' => 500,
            'currency' => 'ATT',
            'frequency' => DonationRecurringPlan::FREQUENCY_MONTHLY,
            'status' => DonationRecurringPlan::STATUS_ACTIVE,
            'next_run_at' => now()->addMonth(),
        ]);

        $this->actingAs($admin);

        $this->post(route('admin.donations.refund', $donation), [
            'reason' => 'Requested by donor',
        ])->assertRedirect();

        $donation->refresh();

        $this->assertSame(Donation::STATUS_REFUNDED, $donation->status);
        $this->assertSame('Requested by donor', $donation->refund_reason);
        $this->assertSame(1000, (int) $donor->wallet()->value('balance'));

        $this->post(route('admin.donations.recurring.status', $plan), [
            'action' => 'pause',
        ])->assertRedirect();

        $this->assertSame(DonationRecurringPlan::STATUS_PAUSED, $plan->fresh()->status);

        $this->post(route('admin.donations.recurring.status', $plan), [
            'action' => 'cancel',
        ])->assertRedirect();

        $this->assertSame(DonationRecurringPlan::STATUS_CANCELLED, $plan->fresh()->status);
    }
}
