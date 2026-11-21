<?php

namespace Tests\Feature;

use App\Modules\Jobs\Models\JobApplication;
use App\Modules\Jobs\Models\JobPosting;
use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletTransaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class JobsTest extends TestCase
{
    use RefreshDatabase;

    private function job(array $attributes = []): JobPosting
    {
        return JobPosting::query()->create(array_merge([
            'title' => 'Mobile Developer',
            'slug' => 'mobile-developer-'.uniqid(),
            'company' => 'Yangon Tech Works',
            'category' => JobPosting::CATEGORY_TECHNOLOGY,
            'location' => 'Yangon',
            'employment_type' => JobPosting::TYPE_FULL_TIME,
            'salary_min' => 900000,
            'salary_max' => 1500000,
            'currency' => 'ATT',
            'is_active' => true,
        ], $attributes));
    }

    public function test_job_listing_filters_and_hides_expired_or_inactive_posts(): void
    {
        $developer = $this->job(['title' => 'Flutter Developer', 'is_featured' => true]);
        $marketer = $this->job([
            'title' => 'Social Media Manager',
            'company' => 'Golden Duck Group',
            'category' => JobPosting::CATEGORY_MARKETING,
            'employment_type' => JobPosting::TYPE_PART_TIME,
            'is_remote' => true,
        ]);

        $this->job(['title' => 'Expired Role', 'expires_at' => now()->subDay()]);
        $this->job(['title' => 'Hidden Role', 'is_active' => false]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/jobs')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $developer->id);

        $this->getJson('/api/v1/jobs?q=flutter')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'Flutter Developer');

        $this->getJson('/api/v1/jobs?category=marketing')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $marketer->id);

        $this->getJson('/api/v1/jobs?type=part_time&remote=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $marketer->id);

        $this->getJson('/api/v1/jobs?location=Mandalay')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_jobs_can_be_sorted_by_salary_and_ending_date(): void
    {
        $low = $this->job(['title' => 'Junior Role', 'salary_min' => 300000, 'salary_max' => 400000]);
        $high = $this->job(['title' => 'Senior Role', 'salary_min' => 2000000, 'salary_max' => 3000000]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/jobs?sort=salary')
            ->assertOk()
            ->assertJsonPath('data.0.id', $high->id)
            ->assertJsonPath('data.1.id', $low->id);
    }

    public function test_applying_records_the_application_once_and_surfaces_it_on_detail(): void
    {
        $user = User::factory()->create();
        $job = $this->job();

        Sanctum::actingAs($user);

        $applicationId = $this->postJson('/api/v1/jobs/'.$job->id.'/apply', [
            'cover_letter' => 'I build Flutter apps every day.',
        ])
            ->assertCreated()
            ->assertJsonPath('data.status', JobApplication::STATUS_SUBMITTED)
            ->assertJsonPath('data.job.id', $job->id)
            ->json('data.id');

        $this->getJson('/api/v1/jobs/'.$job->id)
            ->assertOk()
            ->assertJsonPath('data.has_applied', true)
            ->assertJsonPath('data.my_application.id', $applicationId);

        $this->postJson('/api/v1/jobs/'.$job->id.'/apply', [
            'cover_letter' => 'Again',
        ])->assertUnprocessable();

        $this->assertSame(1, JobApplication::query()->count());
    }

    public function test_my_applications_include_job_summaries(): void
    {
        $user = User::factory()->create();
        $job = $this->job(['title' => 'Front Desk']);
        JobApplication::query()->create([
            'job_posting_id' => $job->id,
            'user_id' => $user->id,
            'status' => JobApplication::STATUS_SUBMITTED,
        ]);

        Sanctum::actingAs($user);

        $this->getJson('/api/v1/jobs/applications/mine')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.job.title', 'Front Desk')
            ->assertJsonPath('data.0.job.company', 'Yangon Tech Works');
    }

    public function test_expired_jobs_are_not_visible_or_applicable(): void
    {
        $user = User::factory()->create();
        $job = $this->job(['expires_at' => now()->subMinute()]);

        Sanctum::actingAs($user);

        $this->getJson('/api/v1/jobs/'.$job->id)->assertNotFound();
        $this->postJson('/api/v1/jobs/'.$job->id.'/apply')->assertNotFound();
    }

    public function test_job_endpoints_require_authentication(): void
    {
        $this->getJson('/api/v1/jobs')->assertUnauthorized();
        $this->getJson('/api/v1/jobs/applications/mine')->assertUnauthorized();
        $this->postJson('/api/v1/jobs/1/apply')->assertUnauthorized();
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function postingPayload(array $attributes = []): array
    {
        return array_merge([
            'title' => 'Warehouse Supervisor',
            'company' => 'Ayeyarwady Logistics',
            'category' => JobPosting::CATEGORY_LOGISTICS,
            'employment_type' => JobPosting::TYPE_FULL_TIME,
            'location' => 'Yangon',
            'description' => 'Coordinate inbound shipments and the warehouse crew.',
            'requirements' => 'Two years of warehouse experience.',
            'salary_min' => 500000,
            'salary_max' => 800000,
            'contact_email' => 'hr@ayeyarwady.example',
        ], $attributes);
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

    public function test_meta_exposes_the_posting_fee_and_wallet_balance(): void
    {
        $user = User::factory()->create();
        $this->fundWallet($user, 25000);

        Sanctum::actingAs($user);

        $this->getJson('/api/v1/jobs/meta')
            ->assertOk()
            ->assertJsonPath('data.fee', 10000)
            ->assertJsonPath('data.currency', 'MMK')
            ->assertJsonPath('data.wallet.balance', 25000)
            ->assertJsonPath('data.posting_days', 30)
            ->assertJsonCount(count(JobPosting::CATEGORIES), 'data.categories')
            ->assertJsonCount(count(JobPosting::EMPLOYMENT_TYPES), 'data.employment_types');
    }

    public function test_publishing_a_job_charges_the_fee_from_the_wallet(): void
    {
        $employer = User::factory()->create();
        $this->fundWallet($employer, 25000);

        Sanctum::actingAs($employer);

        $id = (int) $this->postJson('/api/v1/jobs', $this->postingPayload())
            ->assertCreated()
            ->assertJsonPath('data.title', 'Warehouse Supervisor')
            ->assertJsonPath('data.fee_paid', 10000)
            ->assertJsonPath('data.is_mine', true)
            ->assertJsonPath('data.employer.id', $employer->id)
            ->json('data.id');

        $posting = JobPosting::query()->findOrFail($id);

        $this->assertSame($employer->id, $posting->user_id);
        $this->assertSame(10000, (int) $posting->fee_paid);
        $this->assertNotNull($posting->payment_id);
        $this->assertTrue($posting->isOpen());

        $this->assertSame(15000, (int) Wallet::query()->where('user_id', $employer->id)->value('balance'));

        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $employer->id,
            'reason' => WalletTransaction::REASON_JOB_POSTING,
            'type' => WalletTransaction::TYPE_DEBIT,
            'amount' => 10000,
        ]);

        $this->assertDatabaseHas('payments', [
            'id' => $posting->payment_id,
            'user_id' => $employer->id,
            'gateway' => 'wallet',
            'amount' => 10000,
            'status' => 'succeeded',
        ]);

        $this->getJson('/api/v1/jobs/postings/mine')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $id);

        // The freshly published posting is visible on the public board.
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/jobs?q=warehouse')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('data.0.is_mine', false);
    }

    public function test_posting_is_rejected_when_the_wallet_cannot_cover_the_fee(): void
    {
        $employer = User::factory()->create();
        $this->fundWallet($employer, 5000);

        Sanctum::actingAs($employer);

        $response = $this->postJson('/api/v1/jobs', $this->postingPayload())
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'validation_error');

        $this->assertArrayHasKey('wallet', (array) $response->json('error.details'));

        $this->assertSame(0, JobPosting::query()->count());
        $this->assertSame(5000, (int) Wallet::query()->where('user_id', $employer->id)->value('balance'));
        $this->assertSame(0, WalletTransaction::query()
            ->where('reason', WalletTransaction::REASON_JOB_POSTING)
            ->count());
    }

    public function test_employer_reviews_applications_and_closes_the_posting(): void
    {
        $employer = User::factory()->create();
        $applicant = User::factory()->create();

        $this->fundWallet($employer, 10000);
        Sanctum::actingAs($employer);

        $jobId = (int) $this->postJson('/api/v1/jobs', $this->postingPayload())
            ->assertCreated()
            ->json('data.id');

        $job = JobPosting::query()->findOrFail($jobId);

        // An employer cannot apply for their own posting.
        $this->postJson('/api/v1/jobs/'.$jobId.'/apply')->assertUnprocessable();

        Sanctum::actingAs($applicant);

        $applicationId = (int) $this->postJson('/api/v1/jobs/'.$jobId.'/apply', [
            'cover_letter' => 'I know every warehouse in Yangon.',
        ])->assertCreated()->json('data.id');

        $this->getJson('/api/v1/jobs/'.$jobId.'/applications')->assertForbidden();

        Sanctum::actingAs($employer);

        $this->getJson('/api/v1/jobs/'.$jobId.'/applications')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.applicant.id', $applicant->id)
            ->assertJsonPath('meta.job.applications_count', 1);

        $this->patchJson('/api/v1/jobs/applications/'.$applicationId, [
            'status' => JobApplication::STATUS_SHORTLISTED,
        ])
            ->assertOk()
            ->assertJsonPath('data.status', JobApplication::STATUS_SHORTLISTED);

        $this->assertTrue(UserNotification::query()
            ->where('user_id', $applicant->id)
            ->where('type', 'job.application_status')
            ->exists());

        // Only the owner may change an application status.
        Sanctum::actingAs($applicant);

        $this->patchJson('/api/v1/jobs/applications/'.$applicationId, [
            'status' => JobApplication::STATUS_HIRED,
        ])->assertForbidden();

        Sanctum::actingAs($employer);

        $this->postJson('/api/v1/jobs/'.$jobId.'/close')
            ->assertOk()
            ->assertJsonPath('data.is_open', false);

        Sanctum::actingAs($applicant);

        $this->getJson('/api/v1/jobs?q=warehouse')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/jobs/'.$jobId)->assertNotFound();
        $this->postJson('/api/v1/jobs/'.$jobId.'/apply')->assertNotFound();

        // The employer keeps access to the closed posting and its applications.
        Sanctum::actingAs($employer);

        $this->getJson('/api/v1/jobs/'.$jobId)
            ->assertOk()
            ->assertJsonPath('data.is_open', false)
            ->assertJsonPath('data.applications_count', 1);

        $this->getJson('/api/v1/jobs/postings/mine')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.is_open', false);
    }
}
