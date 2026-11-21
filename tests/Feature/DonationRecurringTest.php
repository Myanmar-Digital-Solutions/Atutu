<?php

namespace Tests\Feature;

use App\Modules\Donations\Models\Donation;
use App\Modules\Donations\Models\DonationCampaign;
use App\Modules\Donations\Models\DonationRecurringPlan;
use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DonationRecurringTest extends TestCase
{
    use RefreshDatabase;

    private function campaign(array $attributes = []): DonationCampaign
    {
        return DonationCampaign::query()->create(array_merge([
            'title' => 'Clean water',
            'slug' => 'clean-water-'.uniqid(),
            'organization' => 'Mingalar Foundation',
            'category' => DonationCampaign::CATEGORY_EDUCATION,
            'goal_amount' => 50000,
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

    private function plan(User $user, DonationCampaign $campaign, array $attributes = []): DonationRecurringPlan
    {
        return DonationRecurringPlan::query()->create(array_merge([
            'user_id' => $user->id,
            'donation_campaign_id' => $campaign->id,
            'amount' => 1000,
            'currency' => 'ATT',
            'frequency' => DonationRecurringPlan::FREQUENCY_WEEKLY,
            'status' => DonationRecurringPlan::STATUS_ACTIVE,
            'next_run_at' => now()->subMinute(),
        ], $attributes));
    }

    public function test_donors_can_create_update_pause_resume_and_cancel_plans(): void
    {
        $user = User::factory()->create();
        $this->fund($user, 10000);
        $campaign = $this->campaign();

        Sanctum::actingAs($user);

        $planId = (int) $this->postJson('/api/v1/donation-recurring', [
            'donation_campaign_id' => $campaign->id,
            'amount' => 1500,
            'frequency' => 'monthly',
            'message' => 'Every month',
        ])
            ->assertCreated()
            ->assertJsonPath('data.recurring_donation.status', DonationRecurringPlan::STATUS_ACTIVE)
            ->assertJsonPath('data.recurring_donation.frequency', 'monthly')
            ->assertJsonPath('data.recurring_donation.campaign.id', $campaign->id)
            ->json('data.recurring_donation.id');

        $this->getJson('/api/v1/donation-recurring')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $planId);

        $this->patchJson('/api/v1/donation-recurring/'.$planId, [
            'amount' => 2000,
            'anonymous' => true,
        ])
            ->assertOk()
            ->assertJsonPath('data.recurring_donation.amount', 2000)
            ->assertJsonPath('data.recurring_donation.anonymous', true);

        $this->postJson('/api/v1/donation-recurring/'.$planId.'/pause')
            ->assertOk()
            ->assertJsonPath('data.recurring_donation.status', DonationRecurringPlan::STATUS_PAUSED);

        $this->postJson('/api/v1/donation-recurring/'.$planId.'/resume')
            ->assertOk()
            ->assertJsonPath('data.recurring_donation.status', DonationRecurringPlan::STATUS_ACTIVE);

        $this->postJson('/api/v1/donation-recurring/'.$planId.'/cancel')
            ->assertOk()
            ->assertJsonPath('data.recurring_donation.status', DonationRecurringPlan::STATUS_CANCELLED);
    }

    public function test_retried_plan_creation_with_the_same_key_creates_one_plan(): void
    {
        $user = User::factory()->create();
        $campaign = $this->campaign();

        Sanctum::actingAs($user);

        $payload = [
            'donation_campaign_id' => $campaign->id,
            'amount' => 1500,
            'frequency' => 'monthly',
        ];
        $headers = ['Idempotency-Key' => 'recurring-retry-0001'];

        $first = $this->postJson('/api/v1/donation-recurring', $payload, $headers)->assertCreated();
        $second = $this->postJson('/api/v1/donation-recurring', $payload, $headers)->assertCreated();

        $first->assertHeaderMissing('Idempotency-Replayed');
        $second->assertHeader('Idempotency-Replayed', 'true');

        $this->assertSame(
            $first->json('data.recurring_donation.id'),
            $second->json('data.recurring_donation.id'),
        );
        $this->assertSame(1, DonationRecurringPlan::query()->count());
    }

    public function test_plans_are_private_to_their_owner(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $campaign = $this->campaign();
        $plan = $this->plan($owner, $campaign);

        Sanctum::actingAs($other);

        $this->postJson('/api/v1/donation-recurring/'.$plan->id.'/pause')->assertNotFound();
        $this->patchJson('/api/v1/donation-recurring/'.$plan->id, ['amount' => 900])->assertNotFound();
    }

    public function test_due_plans_debit_the_wallet_once_and_advance_the_schedule(): void
    {
        $user = User::factory()->create();
        $this->fund($user, 2500);
        $campaign = $this->campaign();
        $plan = $this->plan($user, $campaign, ['amount' => 1000]);

        $this->artisan('donations:process-recurring')->assertSuccessful();

        $donation = Donation::query()->sole();

        $this->assertSame($plan->id, (int) $donation->recurring_plan_id);
        $this->assertSame(1000, (int) $donation->amount);
        $this->assertSame(Donation::STATUS_COMPLETED, $donation->status);
        $this->assertSame($campaign->id, (int) $donation->donation_campaign_id);

        $this->assertSame(1500, (int) $user->wallet()->value('balance'));
        $plan->refresh();

        $this->assertNotNull($plan->last_run_at);
        $this->assertSame($donation->id, (int) $plan->last_donation_id);
        $this->assertTrue($plan->next_run_at->isFuture());

        $this->artisan('donations:process-recurring')->assertSuccessful();

        $this->assertSame(1, Donation::query()->count());
    }

    public function test_failed_debits_pause_the_plan_after_the_configured_attempts(): void
    {
        $user = User::factory()->create();
        $campaign = $this->campaign();
        $plan = $this->plan($user, $campaign, ['amount' => 1000, 'failures' => 2]);

        $this->artisan('donations:process-recurring')->assertSuccessful();

        $plan->refresh();

        $this->assertSame(0, Donation::query()->count());
        $this->assertSame(DonationRecurringPlan::STATUS_PAUSED, $plan->status);
        $this->assertSame(3, (int) $plan->failures);

        $this->assertTrue(UserNotification::query()
            ->where('user_id', $user->id)
            ->where('type', 'donation.recurring_paused')
            ->exists());
    }

    public function test_closed_campaigns_pause_their_recurring_plans_without_charging(): void
    {
        $user = User::factory()->create();
        $this->fund($user, 5000);
        $campaign = $this->campaign(['closed_at' => now(), 'is_active' => false]);
        $plan = $this->plan($user, $campaign);

        $this->artisan('donations:process-recurring')->assertSuccessful();

        $plan->refresh();

        $this->assertSame(DonationRecurringPlan::STATUS_PAUSED, $plan->status);
        $this->assertSame(0, Donation::query()->count());
        $this->assertSame(5000, (int) $user->wallet()->value('balance'));

        $this->assertTrue(UserNotification::query()
            ->where('user_id', $user->id)
            ->where('type', 'donation.recurring_paused')
            ->exists());
    }
}
