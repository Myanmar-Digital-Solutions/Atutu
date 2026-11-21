<?php

namespace Tests\Feature;

use App\Modules\HireMe\Models\HireBid;
use App\Modules\HireMe\Models\HireInvoice;
use App\Modules\HireMe\Models\HireProfile;
use App\Modules\HireMe\Models\HireServiceRequest;
use App\Modules\Jobs\Models\JobApplication;
use App\Modules\Jobs\Models\JobPosting;
use App\Modules\Jobs\Models\JobTeam;
use App\Modules\Jobs\Models\JobTeamEarning;
use App\Modules\Jobs\Models\JobTeamEngagement;
use App\Modules\Jobs\Models\JobTeamReview;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class JobTeamEconomyTest extends TestCase
{
    use RefreshDatabase;

    private function crew(User $owner, User ...$members): JobTeam
    {
        Sanctum::actingAs($owner);

        $id = (int) $this->postJson('/api/v1/job-teams', [
            'name' => 'Harbour Crew',
            'profession' => HireProfile::PROFESSION_TEACHER,
            'headline' => 'Exam tutors who work as one team',
            'city' => 'Yangon',
            'skills' => ['maths', 'physics'],
            'availability' => [['day' => 'mon', 'from' => '09:00', 'to' => '17:00']],
        ])->assertCreated()->json('data.id');

        $team = JobTeam::query()->findOrFail($id);

        foreach ($members as $member) {
            Sanctum::actingAs($member);
            $this->postJson('/api/v1/job-teams/join', ['invite_code' => $team->invite_code])->assertOk();
        }

        return $team;
    }

    private function profilePayload(): array
    {
        return [
            'provider_type' => HireProfile::PROVIDER_FREELANCE,
            'profession' => HireProfile::PROFESSION_TEACHER,
            'headline' => 'Maths and physics tutor',
            'bio' => 'Ten years of exam-focused tutoring around Yangon.',
            'hourly_rate' => 8000,
            'experience_years' => 10,
            'service_radius_km' => 20,
            'base_address' => 'Hlaing Township, Yangon',
            'latitude' => 16.8409,
            'longitude' => 96.1735,
        ];
    }

    private function createProfessional(): User
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->putJson('/api/v1/hire/profile', $this->profilePayload())
            ->assertCreated()
            ->assertJsonPath('data.status', HireProfile::STATUS_APPROVED);

        return $user->refresh();
    }

    private function fundWallet(User $user, int $amount): void
    {
        Sanctum::actingAs($user);

        $methodId = (int) $this->postJson('/api/payment-methods', [
            'type' => 'card',
            'card_number' => '4242424242424242',
            'exp_month' => 12,
            'exp_year' => now()->year + 2,
            'cvv' => '123',
        ])->assertCreated()->json('id');

        $this->postJson('/api/wallet/topups', [
            'amount' => $amount,
            'payment_method_id' => $methodId,
        ])->assertCreated();
    }

    private function createRequest(User $customer): int
    {
        Sanctum::actingAs($customer);

        return (int) $this->postJson('/api/v1/hire/requests', [
            'profession' => HireProfile::PROFESSION_TEACHER,
            'title' => 'Maths tutor needed this evening',
            'description' => 'Grade 10 trigonometry for 90 minutes at home.',
            'budget_type' => HireServiceRequest::BUDGET_FIXED,
            'budget_min' => 8000,
            'budget_max' => 12000,
            'urgency' => HireServiceRequest::URGENCY_TODAY,
            'address' => 'Bahan Township, Yangon',
            'latitude' => 16.8060,
            'longitude' => 96.1560,
        ])->assertCreated()->json('data.id');
    }

    public function test_only_the_lead_can_set_payout_weights_and_they_cannot_exceed_100_percent(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $team = $this->crew($owner, $member);

        Sanctum::actingAs($member);
        $this->patchJson('/api/v1/job-teams/'.$team->id.'/members/'.$member->id, [
            'payout_bps' => 3000,
        ])->assertUnprocessable();

        Sanctum::actingAs($owner);
        $this->patchJson('/api/v1/job-teams/'.$team->id.'/members/'.$member->id, [
            'payout_bps' => 3000,
            'title' => 'Lead tutor',
        ])->assertOk()->assertJsonPath('data.payout_bps', 3000);

        $this->patchJson('/api/v1/job-teams/'.$team->id.'/members/'.$member->id, [
            'payout_bps' => 11000,
        ])->assertUnprocessable();

        $plan = app(\App\Modules\Jobs\Services\JobTeamService::class)->payoutPlan($team->refresh());

        $this->assertSame(10000, array_sum(array_column($plan, 'bps')));
        $this->assertSame(3000, (int) collect($plan)->firstWhere('user_id', $member->id)['bps']);
        $this->assertSame(7000, (int) collect($plan)->firstWhere('user_id', $owner->id)['bps']);
    }

    public function test_a_crew_applies_to_a_job_as_one_unit(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $employer = User::factory()->create();
        $team = $this->crew($owner, $member);

        $job = JobPosting::query()->create([
            'user_id' => $employer->id,
            'title' => 'Weekend exam tutors',
            'slug' => 'weekend-exam-tutors-'.uniqid(),
            'company' => 'Bright Future',
            'category' => JobPosting::CATEGORY_EDUCATION,
            'employment_type' => JobPosting::TYPE_PART_TIME,
            'description' => 'Two tutors for a weekend revision camp.',
            'currency' => 'ATT',
            'is_active' => true,
        ]);

        Sanctum::actingAs($owner);
        $response = $this->postJson('/api/v1/job-teams/'.$team->id.'/jobs/'.$job->id.'/apply', [
            'message' => 'Our crew can cover both days.',
        ])->assertCreated();

        $application = JobApplication::query()->firstOrFail();
        $engagement = JobTeamEngagement::query()->firstOrFail();

        $this->assertSame($team->id, (int) $application->team_id);
        $this->assertSame(JobTeamEngagement::STATUS_APPLIED, $engagement->status);
        $this->assertSame($team->id, (int) $engagement->team_id);
        $this->assertNotEmpty($engagement->payout_plan);
        $this->assertSame(10000, array_sum(array_column($engagement->payout_plan, 'bps')));
        $this->assertSame($engagement->id, (int) $application->fresh()->teamEngagement?->id);

        // The employer sees the crew behind the application.
        Sanctum::actingAs($employer);
        $this->getJson('/api/v1/jobs/applications/'.$application->id)
            ->assertOk()
            ->assertJsonPath('data.team.id', $team->id)
            ->assertJsonPath('data.team_engagement.id', $engagement->id)
            ->assertJsonPath('data.team_engagement.status', JobTeamEngagement::STATUS_APPLIED);

        // Outsiders cannot apply on behalf of the crew.
        $outsider = User::factory()->create();
        Sanctum::actingAs($outsider);
        $this->postJson('/api/v1/job-teams/'.$team->id.'/jobs/'.$job->id.'/apply')
            ->assertForbidden();
    }

    public function test_a_team_bid_settles_into_member_wallets_and_updates_the_crew(): void
    {
        $owner = $this->createProfessional();
        $member = User::factory()->create();
        $customer = User::factory()->create();

        $team = $this->crew($owner, $member);

        Sanctum::actingAs($owner);
        $this->patchJson('/api/v1/job-teams/'.$team->id.'/members/'.$member->id, [
            'payout_bps' => 3000,
        ])->assertOk();

        $this->fundWallet($customer, 50000);
        $requestId = $this->createRequest($customer);

        Sanctum::actingAs($owner);
        $bidResponse = $this->postJson('/api/v1/job-teams/'.$team->id.'/hire-requests/'.$requestId.'/bids', [
            'amount' => 5000,
            'message' => 'Our crew can take this tonight.',
            'source' => 'crew',
        ])->assertCreated();

        $bidId = (int) $bidResponse->json('data.bid.id');
        $engagementId = (int) $bidResponse->json('data.engagement.id');

        $this->assertDatabaseHas('hire_bids', [
            'id' => $bidId,
            'team_id' => $team->id,
            'status' => HireBid::STATUS_PENDING,
        ]);

        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/hire/bids/'.$bidId.'/accept')
            ->assertOk()
            ->assertJsonPath('data.status', HireServiceRequest::STATUS_ASSIGNED);

        $this->assertDatabaseHas('hire_service_requests', [
            'id' => $requestId,
            'team_id' => $team->id,
        ]);

        $engagement = JobTeamEngagement::query()->findOrFail($engagementId);
        $this->assertSame(JobTeamEngagement::STATUS_ACCEPTED, $engagement->status);

        Sanctum::actingAs($owner);
        foreach ([
            HireServiceRequest::STATUS_EN_ROUTE,
            HireServiceRequest::STATUS_ARRIVED,
            HireServiceRequest::STATUS_IN_PROGRESS,
        ] as $status) {
            $this->postJson('/api/v1/hire/requests/'.$requestId.'/status', [
                'status' => $status,
                'latitude' => 16.81,
                'longitude' => 96.16,
            ])->assertOk();
        }

        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/hire/requests/'.$requestId.'/status', [
            'status' => HireServiceRequest::STATUS_COMPLETED,
        ])->assertOk();

        $invoice = HireInvoice::query()->where('service_request_id', $requestId)->firstOrFail();

        $this->assertSame($team->id, (int) $invoice->team_id);
        $this->assertSame(HireInvoice::STATUS_PAID, $invoice->status);

        // 5000 gross - 500 commission = 4500 net, split 70/30.
        $this->assertSame(3150, (int) Wallet::query()->where('user_id', $owner->id)->value('balance'));
        $this->assertSame(1350, (int) Wallet::query()->where('user_id', $member->id)->value('balance'));

        $earnings = JobTeamEarning::query()->where('invoice_id', $invoice->id)->get();
        $this->assertCount(2, $earnings);
        $this->assertSame(4500, (int) $earnings->sum('amount'));
        $this->assertSame(JobTeamEarning::STATUS_PAID, $earnings->first()->status);

        $team->refresh();
        $this->assertSame(4500, (int) $team->total_earnings);
        $this->assertSame(1, (int) $team->completed_engagements);

        $engagement->refresh();
        $this->assertSame(JobTeamEngagement::STATUS_COMPLETED, $engagement->status);
        $this->assertSame(4500, (int) $engagement->net);
        $this->assertSame(500, (int) $engagement->platform_fee);

        // The employer reviews the crew, and the cached rating follows.
        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/engagements/'.$engagement->id.'/review', [
            'rating' => 5,
            'work_quality' => 5,
            'timeliness' => 4,
            'communication' => 5,
            'comment' => 'Sharp, punctual and good with the students.',
        ])->assertCreated()->assertJsonPath('data.rating', 5);

        $team->refresh();
        $this->assertSame(5.0, (float) $team->rating_avg);
        $this->assertSame(1, (int) $team->reviews_count);
        $this->assertSame(1, JobTeamReview::query()->count());
    }
}
