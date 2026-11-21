<?php

namespace Tests\Feature;

use App\Modules\Jobs\Models\JobApplication;
use App\Modules\Jobs\Models\JobPosting;
use App\Modules\Jobs\Models\JobShare;
use App\Modules\Jobs\Models\JobShareReward;
use App\Modules\Jobs\Models\JobTeam;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class JobReferralTest extends TestCase
{
    use RefreshDatabase;

    private function assertFieldError(TestResponse $response, string $field): void
    {
        $response->assertUnprocessable();

        $details = (array) $response->json('error.details');
        $fields = isset($details['fields']) && is_array($details['fields']) ? $details['fields'] : $details;

        $this->assertArrayHasKey($field, $fields);
    }

    private function job(User $employer, array $attributes = []): JobPosting
    {
        return JobPosting::query()->create(array_merge([
            'user_id' => $employer->id,
            'title' => 'Electrician',
            'slug' => 'electrician-'.uniqid(),
            'company' => 'Yangon Tech Works',
            'category' => JobPosting::CATEGORY_CONSTRUCTION,
            'location' => 'Yangon',
            'employment_type' => JobPosting::TYPE_FULL_TIME,
            'description' => 'Wire a new shop.',
            'currency' => 'ATT',
            'is_active' => true,
        ], $attributes));
    }

    private function share(JobPosting $job, User $sharer, array $attributes = []): JobShare
    {
        Sanctum::actingAs($sharer);

        $id = $this->postJson('/api/v1/jobs/'.$job->id.'/share', $attributes)
            ->assertCreated()
            ->json('data.id');

        return JobShare::query()->findOrFail($id);
    }

    private function apply(JobPosting $job, User $applicant, string $token): JobApplication
    {
        Sanctum::actingAs($applicant);

        $id = $this->postJson('/api/v1/jobs/'.$job->id.'/apply', [
            'cover_letter' => 'I can do this.',
            'share_token' => $token,
        ])->assertCreated()->json('data.id');

        return JobApplication::query()->findOrFail($id);
    }

    private function hire(User $employer, JobApplication $application): void
    {
        Sanctum::actingAs($employer);

        $this->patchJson('/api/v1/jobs/applications/'.$application->id, [
            'status' => JobApplication::STATUS_HIRED,
        ])->assertOk();
    }

    private function balance(User $user): int
    {
        return app(WalletService::class)->wallet($user)->balance;
    }

    public function test_shared_application_pays_the_sharer_when_the_candidate_is_hired(): void
    {
        $employer = User::factory()->create();
        $sharer = User::factory()->create();
        $applicant = User::factory()->create();
        $job = $this->job($employer);

        $share = $this->share($job, $sharer, ['channel' => 'link', 'note' => 'Great fit for you']);

        $this->assertStringContainsString($share->uuid, $share->shareUrl());
        $this->assertSame(0, $share->applications_count);

        $application = $this->apply($job, $applicant, $share->uuid);

        $this->assertSame($share->id, $application->job_share_id);
        $this->assertSame(1, $share->refresh()->applications_count);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $sharer->id,
            'type' => 'job.share_application',
        ]);

        $this->hire($employer, $application);

        $this->assertSame(1, $share->refresh()->hires_count);

        $reward = JobShareReward::query()
            ->where('job_application_id', $application->id)
            ->where('user_id', $sharer->id)
            ->firstOrFail();

        $this->assertSame(JobShareReward::ROLE_SHARER, $reward->role);
        $this->assertSame(5000, $reward->amount);
        $this->assertSame(JobShareReward::STATUS_PAID, $reward->status);
        $this->assertSame(5000, $this->balance($sharer));
        $this->assertSame(0, $this->balance($applicant));

        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $sharer->id,
            'reason' => WalletTransaction::REASON_JOB_REFERRAL_REWARD,
            'amount' => 5000,
        ]);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $sharer->id,
            'type' => 'job.referral_reward',
        ]);

        $this->hire($employer, $application);

        $this->assertSame(1, JobShareReward::query()->where('job_application_id', $application->id)->count());
        $this->assertSame(5000, $this->balance($sharer));
    }

    public function test_team_share_splits_the_reward_with_the_hired_member(): void
    {
        $employer = User::factory()->create();
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $job = $this->job($employer);

        Sanctum::actingAs($owner);
        $teamId = $this->postJson('/api/v1/job-teams', [
            'name' => 'Downtown Crew',
            'profession' => 'Electrician',
        ])->assertCreated()->json('data.id');

        $inviteCode = JobTeam::query()->findOrFail($teamId)->invite_code;

        Sanctum::actingAs($member);
        $this->postJson('/api/v1/job-teams/join', ['invite_code' => $inviteCode])->assertOk();

        $share = $this->share($job, $owner, ['team_id' => $teamId, 'channel' => 'team']);
        $application = $this->apply($job, $member, $share->uuid);

        $this->hire($employer, $application);

        $sharerReward = JobShareReward::query()
            ->where('job_application_id', $application->id)
            ->where('user_id', $owner->id)
            ->firstOrFail();
        $memberReward = JobShareReward::query()
            ->where('job_application_id', $application->id)
            ->where('user_id', $member->id)
            ->firstOrFail();

        $this->assertSame(3000, $sharerReward->amount);
        $this->assertSame(2000, $memberReward->amount);
        $this->assertSame(JobShareReward::ROLE_TEAM_MEMBER, $memberReward->role);
        $this->assertSame(3000, $this->balance($owner));
        $this->assertSame(2000, $this->balance($member));
    }

    public function test_self_referral_and_mismatched_tokens_are_rejected(): void
    {
        $employer = User::factory()->create();
        $sharer = User::factory()->create();
        $job = $this->job($employer);
        $otherJob = $this->job($employer, ['title' => 'Plumber']);

        $share = $this->share($job, $sharer);

        Sanctum::actingAs($sharer);
        $this->assertFieldError(
            $this->postJson('/api/v1/jobs/'.$job->id.'/apply', ['share_token' => $share->uuid]),
            'share_token',
        );

        Sanctum::actingAs(User::factory()->create());
        $this->assertFieldError(
            $this->postJson('/api/v1/jobs/'.$otherJob->id.'/apply', ['share_token' => $share->uuid]),
            'share_token',
        );

        $this->assertFieldError(
            $this->postJson('/api/v1/jobs/'.$job->id.'/apply', ['share_token' => 'not-a-real-token']),
            'share_token',
        );

        $this->assertSame(0, JobApplication::query()->count());
    }

    public function test_monthly_cap_stops_further_rewards_and_notifies_the_sharer(): void
    {
        config()->set('atutu.jobs.referral.reward_amount', 5000);
        config()->set('atutu.jobs.referral.monthly_cap', 5000);

        $employer = User::factory()->create();
        $sharer = User::factory()->create();
        $firstApplicant = User::factory()->create();
        $secondApplicant = User::factory()->create();
        $firstJob = $this->job($employer);
        $secondJob = $this->job($employer, ['title' => 'Site Supervisor']);

        $firstShare = $this->share($firstJob, $sharer);
        $this->hire($employer, $this->apply($firstJob, $firstApplicant, $firstShare->uuid));
        $this->assertSame(5000, $this->balance($sharer));

        $secondShare = $this->share($secondJob, $sharer);
        $this->hire($employer, $this->apply($secondJob, $secondApplicant, $secondShare->uuid));

        $this->assertSame(5000, $this->balance($sharer));
        $this->assertSame(1, JobShareReward::query()->where('user_id', $sharer->id)->count());
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $sharer->id,
            'type' => 'job.referral_reward_capped',
        ]);
    }

    public function test_employer_sharing_their_own_posting_earns_no_reward(): void
    {
        $employer = User::factory()->create();
        $applicant = User::factory()->create();
        $job = $this->job($employer);

        $share = $this->share($job, $employer);
        $this->hire($employer, $this->apply($job, $applicant, $share->uuid));

        $this->assertSame(0, JobShareReward::query()->count());
        $this->assertSame(0, $this->balance($employer));
    }

    public function test_sharing_to_a_team_requires_membership(): void
    {
        $employer = User::factory()->create();
        $owner = User::factory()->create();
        $outsider = User::factory()->create();
        $job = $this->job($employer);

        Sanctum::actingAs($owner);
        $teamId = $this->postJson('/api/v1/job-teams', [
            'name' => 'Crew',
            'profession' => 'Mason',
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($outsider);
        $this->assertFieldError(
            $this->postJson('/api/v1/jobs/'.$job->id.'/share', ['team_id' => $teamId]),
            'team_id',
        );
    }

    public function test_public_share_preview_returns_the_job_and_counts_clicks(): void
    {
        $employer = User::factory()->create();
        $sharer = User::factory()->create(['name' => 'Su Myat']);
        $job = $this->job($employer);
        $share = $this->share($job, $sharer, ['channel' => 'sms']);

        $this->getJson('/api/v1/job-shares/'.$share->uuid)
            ->assertOk()
            ->assertJsonPath('data.job.id', $job->id)
            ->assertJsonPath('data.sharer.name', 'Su Myat')
            ->assertJsonPath('data.clicks_count', 1);

        $this->getJson('/api/v1/job-shares/'.$share->uuid)
            ->assertOk()
            ->assertJsonPath('data.clicks_count', 2);

        $this->getJson('/api/v1/job-shares/unknown-token')
            ->assertNotFound();
    }

    public function test_my_shares_include_reward_totals(): void
    {
        $employer = User::factory()->create();
        $sharer = User::factory()->create();
        $applicant = User::factory()->create();
        $job = $this->job($employer);
        $share = $this->share($job, $sharer);
        $this->hire($employer, $this->apply($job, $applicant, $share->uuid));

        Sanctum::actingAs($sharer);

        $this->getJson('/api/v1/jobs/shares/mine')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.token', $share->uuid)
            ->assertJsonPath('data.0.reward_total', 5000)
            ->assertJsonPath('data.0.hires_count', 1);
    }

    public function test_application_without_a_share_token_still_works(): void
    {
        $employer = User::factory()->create();
        $applicant = User::factory()->create();
        $job = $this->job($employer);

        Sanctum::actingAs($applicant);
        $this->postJson('/api/v1/jobs/'.$job->id.'/apply', ['cover_letter' => 'Hello'])
            ->assertCreated()
            ->assertJsonPath('data.job.id', $job->id);

        $this->assertSame(0, JobShareReward::query()->count());
        $this->assertDatabaseHas('job_applications', [
            'job_posting_id' => $job->id,
            'job_share_id' => null,
        ]);
    }
}
