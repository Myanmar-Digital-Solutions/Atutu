<?php

namespace Tests\Feature;

use App\Modules\Jobs\Models\JobAlert;
use App\Modules\Jobs\Models\JobApplication;
use App\Modules\Jobs\Models\JobPosting;
use App\Modules\Jobs\Services\JobBoardService;
use App\Modules\MiniApps\Models\Business;
use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Notifications\Support\NotificationTarget;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletTransaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class JobsEnhancementTest extends TestCase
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
            'description' => 'Build mobile products.',
            'salary_min' => 900000,
            'salary_max' => 1500000,
            'currency' => 'ATT',
            'is_active' => true,
        ], $attributes));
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

    private function business(User $owner, array $attributes = []): Business
    {
        $business = Business::query()->create(array_merge([
            'name' => 'Golden Duck Group',
            'slug' => 'golden-duck-'.uniqid(),
            'category' => Business::CATEGORY_RETAIL,
            'is_active' => true,
        ], $attributes));

        Vendor::query()->create([
            'user_id' => $owner->id,
            'name' => $business->name,
            'slug' => 'vendor-'.uniqid(),
            'status' => Vendor::STATUS_ACTIVE,
        ])->businesses()->attach($business->id);

        return $business;
    }

    private function assertFieldError(TestResponse $response, string $field): void
    {
        $response->assertUnprocessable();

        $details = (array) $response->json('error.details');
        $fields = isset($details['fields']) && is_array($details['fields']) ? $details['fields'] : $details;

        $this->assertArrayHasKey($field, $fields);
    }

    public function test_jobs_can_be_saved_and_listed(): void
    {
        $user = User::factory()->create();
        $job = $this->job();

        Sanctum::actingAs($user);

        $this->postJson('/api/v1/jobs/'.$job->id.'/save')
            ->assertOk()
            ->assertJsonPath('data.saved', true)
            ->assertJsonPath('data.saved_count', 1);

        // Saving twice does not duplicate the bookmark.
        $this->postJson('/api/v1/jobs/'.$job->id.'/save')
            ->assertOk()
            ->assertJsonPath('data.saved_count', 1);

        $this->getJson('/api/v1/jobs/saved')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $job->id)
            ->assertJsonPath('data.0.is_saved', true);

        $this->getJson('/api/v1/jobs')
            ->assertOk()
            ->assertJsonPath('data.0.is_saved', true);

        $this->deleteJson('/api/v1/jobs/'.$job->id.'/save')
            ->assertOk()
            ->assertJsonPath('data.saved', false)
            ->assertJsonPath('data.saved_count', 0);

        $this->getJson('/api/v1/jobs/saved')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_job_alerts_notify_matching_subscribers_on_publish(): void
    {
        config(['atutu.jobs.posting_fee' => 0]);

        $employer = User::factory()->create();
        $subscriber = User::factory()->create();
        $other = User::factory()->create();

        Sanctum::actingAs($subscriber);

        $this->getJson('/api/v1/jobs/alerts')
            ->assertOk()
            ->assertJsonPath('data.enabled', false)
            ->assertJsonPath('data.categories', []);

        $this->putJson('/api/v1/jobs/alerts', [
            'categories' => [JobPosting::CATEGORY_TECHNOLOGY],
            'employment_types' => [JobPosting::TYPE_FULL_TIME],
            'keywords' => 'flutter',
            'remote_only' => false,
            'enabled' => true,
        ])
            ->assertOk()
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.keywords', 'flutter');

        JobAlert::query()->create([
            'user_id' => $other->id,
            'categories' => [JobPosting::CATEGORY_MARKETING],
            'employment_types' => [],
            'enabled' => true,
        ]);

        Sanctum::actingAs($employer);

        $this->postJson('/api/v1/jobs', [
            'title' => 'Flutter Developer',
            'company' => 'Yangon Tech Works',
            'category' => JobPosting::CATEGORY_TECHNOLOGY,
            'employment_type' => JobPosting::TYPE_FULL_TIME,
            'location' => 'Yangon',
            'description' => 'Build Flutter apps.',
            'skills' => ['Flutter', 'Dart', 'flutter'],
        ])
            ->assertCreated()
            ->assertJsonPath('data.skills', ['flutter', 'dart']);

        $this->assertTrue(UserNotification::query()
            ->where('user_id', $subscriber->id)
            ->where('type', 'job.alert')
            ->exists());

        $this->assertFalse(UserNotification::query()
            ->where('user_id', $other->id)
            ->where('type', 'job.alert')
            ->exists());

        $this->assertNotNull(JobAlert::query()->where('user_id', $subscriber->id)->value('last_notified_at'));
    }

    /**
     * Alert fan-out is the heaviest thing a publish does, so both of its limits are
     * pinned: one bulk write for the whole list, and the configured cap on how many
     * subscribers a single posting may reach.
     */
    public function test_alert_subscribers_are_notified_in_one_write_up_to_the_cap(): void
    {
        config(['atutu.jobs.alert_limit' => 3]);

        $employer = User::factory()->create();

        foreach (User::factory()->count(5)->create() as $subscriber) {
            JobAlert::query()->create([
                'user_id' => $subscriber->id,
                'categories' => [JobPosting::CATEGORY_TECHNOLOGY],
                'employment_types' => [],
                'enabled' => true,
            ]);
        }

        $posting = $this->job(['user_id' => $employer->id]);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $sent = app(JobBoardService::class)->notifyAlertSubscribers($posting);

        $bulkWrites = array_filter(
            DB::getQueryLog(),
            fn (array $log): bool => str_contains(mb_strtolower($log['query']), 'insert or ignore')
                && str_contains(mb_strtolower($log['query']), 'user_notifications'),
        );

        DB::disableQueryLog();
        DB::flushQueryLog();

        $this->assertSame(3, $sent);
        $this->assertCount(1, $bulkWrites);
        $this->assertSame(3, UserNotification::query()->where('type', 'job.alert')->count());
        $this->assertSame(3, JobAlert::query()->whereNotNull('last_notified_at')->count());

        // A repeat of the same posting is the same news, so nobody hears it twice.
        $this->assertSame(3, app(JobBoardService::class)->notifyAlertSubscribers($posting));
        $this->assertSame(3, UserNotification::query()->where('type', 'job.alert')->count());
    }

    public function test_renew_feature_and_repost_charge_the_wallet(): void
    {
        config([
            'atutu.jobs.posting_fee' => 10000,
            'atutu.jobs.renew_fee' => 5000,
            'atutu.jobs.featured_fee' => 15000,
            'atutu.jobs.featured_days' => 14,
        ]);

        $employer = User::factory()->create();
        $this->fundWallet($employer, 40000);

        Sanctum::actingAs($employer);

        $job = JobPosting::query()->create([
            'user_id' => $employer->id,
            'title' => 'Store Manager',
            'slug' => 'store-manager-'.uniqid(),
            'company' => 'City Mart',
            'category' => JobPosting::CATEGORY_SALES,
            'employment_type' => JobPosting::TYPE_FULL_TIME,
            'description' => 'Run the store.',
            'currency' => 'ATT',
            'is_active' => true,
            'expires_at' => now()->addDays(10),
            'fee_paid' => 10000,
        ]);

        $balance = fn (): int => (int) Wallet::query()->where('user_id', $employer->id)->value('balance');

        $this->postJson('/api/v1/jobs/'.$job->id.'/renew')
            ->assertOk()
            ->assertJsonPath('data.is_open', true);

        $job->refresh();
        $this->assertTrue($job->expires_at->greaterThan(now()->addDays(39)));
        $this->assertNotNull($job->renewed_at);
        $this->assertSame(35000, $balance());
        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $employer->id,
            'reason' => WalletTransaction::REASON_JOB_RENEWAL,
            'amount' => 5000,
        ]);

        $this->postJson('/api/v1/jobs/'.$job->id.'/feature')
            ->assertOk()
            ->assertJsonPath('data.is_featured', true);

        $job->refresh();
        $this->assertTrue($job->featured_until->greaterThan(now()->addDays(13)));
        $this->assertSame(20000, $balance());
        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $employer->id,
            'reason' => WalletTransaction::REASON_JOB_FEATURE,
            'amount' => 15000,
        ]);

        $copyId = (int) $this->postJson('/api/v1/jobs/'.$job->id.'/repost')
            ->assertCreated()
            ->assertJsonPath('data.title', 'Store Manager')
            ->assertJsonPath('data.is_open', true)
            ->json('data.id');

        $this->assertNotSame($job->id, $copyId);
        $this->assertSame(10000, $balance());
    }

    public function test_paid_posting_actions_fail_when_the_wallet_is_short(): void
    {
        config(['atutu.jobs.renew_fee' => 5000]);

        $employer = User::factory()->create();

        $job = JobPosting::query()->create([
            'user_id' => $employer->id,
            'title' => 'Cashier',
            'slug' => 'cashier-'.uniqid(),
            'company' => 'City Mart',
            'category' => JobPosting::CATEGORY_SALES,
            'employment_type' => JobPosting::TYPE_FULL_TIME,
            'description' => 'Handle the till.',
            'currency' => 'ATT',
            'is_active' => true,
        ]);

        Sanctum::actingAs($employer);

        $response = $this->postJson('/api/v1/jobs/'.$job->id.'/renew')
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'validation_error');

        $this->assertArrayHasKey('wallet', (array) $response->json('error.details'));
        $this->assertSame(0, WalletTransaction::query()
            ->where('reason', WalletTransaction::REASON_JOB_RENEWAL)
            ->count());
    }

    public function test_applicants_can_withdraw_and_the_timeline_tracks_it(): void
    {
        $employer = User::factory()->create();
        $applicant = User::factory()->create();
        $job = $this->job(['user_id' => $employer->id]);

        Sanctum::actingAs($applicant);

        $applicationId = (int) $this->postJson('/api/v1/jobs/'.$job->id.'/apply', [
            'cover_letter' => 'I would love to join.',
        ])->assertCreated()->json('data.id');

        $this->getJson('/api/v1/jobs/applications/'.$applicationId)
            ->assertOk()
            ->assertJsonPath('data.can_withdraw', true)
            ->assertJsonPath('data.timeline.0.type', 'submitted');

        $this->postJson('/api/v1/jobs/applications/'.$applicationId.'/withdraw')
            ->assertOk()
            ->assertJsonPath('data.status', JobApplication::STATUS_WITHDRAWN)
            ->assertJsonPath('data.can_withdraw', false);

        $application = JobApplication::query()->findOrFail($applicationId);
        $this->assertNotNull($application->withdrawn_at);

        $this->assertTrue(UserNotification::query()
            ->where('user_id', $employer->id)
            ->where('type', 'job.application_withdrawn')
            ->exists());

        // A second withdrawal is rejected.
        $this->postJson('/api/v1/jobs/applications/'.$applicationId.'/withdraw')
            ->assertUnprocessable();

        // Only the applicant may withdraw.
        Sanctum::actingAs($employer);
        $this->postJson('/api/v1/jobs/applications/'.$applicationId.'/withdraw')->assertForbidden();
    }

    public function test_employers_can_add_notes_and_schedule_interviews(): void
    {
        $employer = User::factory()->create();
        $applicant = User::factory()->create();
        $job = $this->job(['user_id' => $employer->id]);

        Sanctum::actingAs($applicant);
        $applicationId = (int) $this->postJson('/api/v1/jobs/'.$job->id.'/apply')->assertCreated()->json('data.id');

        Sanctum::actingAs($employer);

        $interviewAt = now()->addDays(3)->setTime(10, 30);

        $this->patchJson('/api/v1/jobs/applications/'.$applicationId, [
            'status' => JobApplication::STATUS_SHORTLISTED,
            'employer_notes' => 'Strong portfolio, move to interview.',
            'interview_at' => $interviewAt->toIso8601String(),
            'interview_mode' => JobApplication::INTERVIEW_MODES[2],
            'interview_location' => 'https://meet.example/interview',
            'interview_notes' => 'Bring two references.',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', JobApplication::STATUS_SHORTLISTED)
            ->assertJsonPath('data.employer_notes', 'Strong portfolio, move to interview.')
            ->assertJsonPath('data.interview_mode', 'video')
            ->assertJsonPath('data.interview_location', 'https://meet.example/interview');

        $this->assertTrue(UserNotification::query()
            ->where('user_id', $applicant->id)
            ->where('type', 'job.interview_scheduled')
            ->exists());

        $timeline = JobApplication::query()->findOrFail($applicationId)->events()->pluck('type')->all();
        $this->assertContains('interview', $timeline);

        // Re-saving the same form must not duplicate timeline events or notify twice.
        $eventsAfterFirstSave = JobApplication::query()->findOrFail($applicationId)->events()->count();

        $this->patchJson('/api/v1/jobs/applications/'.$applicationId, [
            'status' => JobApplication::STATUS_SHORTLISTED,
            'employer_notes' => 'Strong portfolio, move to interview.',
            'interview_at' => $interviewAt->toIso8601String(),
            'interview_mode' => JobApplication::INTERVIEW_MODES[2],
            'interview_location' => 'https://meet.example/interview',
            'interview_notes' => 'Bring two references.',
        ])->assertOk();

        $application = JobApplication::query()->findOrFail($applicationId);
        $this->assertSame($eventsAfterFirstSave, $application->events()->count());
        $this->assertSame(1, $application->events()->where('type', 'interview')->count());
        $this->assertSame(1, UserNotification::query()
            ->where('user_id', $applicant->id)
            ->where('type', 'job.interview_scheduled')
            ->count());

        // Employer notes stay private to the employer.
        Sanctum::actingAs($applicant);

        $this->getJson('/api/v1/jobs/applications/'.$applicationId)
            ->assertOk()
            ->assertJsonMissingPath('data.employer_notes')
            ->assertJsonPath('data.interview_location', 'https://meet.example/interview');
    }

    public function test_discovery_supports_skills_meta_counts_and_similar_jobs(): void
    {
        $owner = User::factory()->create();
        $laravel = $this->job([
            'user_id' => $owner->id,
            'title' => 'Laravel Engineer',
            'skills' => ['laravel', 'php'],
            'salary_max' => 1500000,
        ]);
        $backend = $this->job([
            'title' => 'Backend Engineer',
            'company' => 'Bago Systems',
            'skills' => ['golang'],
        ]);
        $this->job([
            'title' => 'Sales Lead',
            'category' => JobPosting::CATEGORY_MARKETING,
            'location' => 'Mandalay',
        ]);

        $viewer = User::factory()->create();
        Sanctum::actingAs($viewer);

        $this->getJson('/api/v1/jobs?skill=Laravel')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $laravel->id);

        $this->getJson('/api/v1/jobs?skill=cobol')->assertOk()->assertJsonCount(0, 'data');

        $meta = $this->getJson('/api/v1/jobs/meta')->assertOk()->json('data');
        $technology = collect($meta['categories'])->firstWhere('value', JobPosting::CATEGORY_TECHNOLOGY);
        $marketing = collect($meta['categories'])->firstWhere('value', JobPosting::CATEGORY_MARKETING);
        $this->assertSame(2, $technology['count']);
        $this->assertSame(1, $marketing['count']);
        $this->assertContains('Mandalay', array_column($meta['locations'], 'value'));

        $this->getJson('/api/v1/jobs/'.$laravel->id)
            ->assertOk()
            ->assertJsonPath('data.views_count', 1)
            ->assertJsonCount(1, 'meta.similar')
            ->assertJsonPath('meta.similar.0.id', $backend->id);

        // The owner viewing their own posting does not inflate view counts.
        Sanctum::actingAs($owner);
        $this->getJson('/api/v1/jobs/'.$laravel->id)->assertOk();
        $this->assertSame(1, (int) $laravel->fresh()->views_count);
    }

    public function test_maintenance_command_sends_expiry_reminders_and_clears_lapsed_features(): void
    {
        $owner = User::factory()->create();
        $expiring = $this->job(['user_id' => $owner->id, 'expires_at' => now()->addDays(2)]);
        $later = $this->job(['user_id' => $owner->id, 'expires_at' => now()->addDays(20)]);
        $featured = $this->job([
            'user_id' => $owner->id,
            'is_featured' => true,
            'featured_until' => now()->subDay(),
        ]);

        $this->artisan('jobs:maintain', ['--reminder-days' => 3])
            ->expectsOutputToContain('Cleared 1 featured boost(s) and reminded 1 employer(s).')
            ->assertSuccessful();

        $this->assertNotNull($expiring->fresh()->expiry_reminder_sent_at);
        $this->assertNull($later->fresh()->expiry_reminder_sent_at);
        $this->assertFalse((bool) $featured->fresh()->is_featured);

        $this->assertSame(1, UserNotification::query()
            ->where('user_id', $owner->id)
            ->where('type', 'job.expiring')
            ->count());

        // Running again does not resend the reminder.
        $this->artisan('jobs:maintain', ['--reminder-days' => 3])->assertSuccessful();

        $this->assertSame(1, UserNotification::query()
            ->where('user_id', $owner->id)
            ->where('type', 'job.expiring')
            ->count());
    }

    public function test_employers_receive_all_applications_in_one_inbox(): void
    {
        $employer = User::factory()->create();
        $otherEmployer = User::factory()->create();
        $firstApplicant = User::factory()->create();
        $secondApplicant = User::factory()->create();

        $warehouse = $this->job(['user_id' => $employer->id, 'title' => 'Warehouse Lead']);
        $driver = $this->job(['user_id' => $employer->id, 'title' => 'Delivery Driver']);
        $foreign = $this->job(['user_id' => $otherEmployer->id, 'title' => 'Other Role']);

        Sanctum::actingAs($firstApplicant);
        $firstApplicationId = (int) $this->postJson('/api/v1/jobs/'.$warehouse->id.'/apply', [
            'cover_letter' => 'Ten years in logistics.',
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($secondApplicant);
        $this->postJson('/api/v1/jobs/'.$driver->id.'/apply')->assertCreated();

        JobApplication::query()->create([
            'job_posting_id' => $foreign->id,
            'user_id' => $firstApplicant->id,
            'status' => JobApplication::STATUS_SUBMITTED,
            'status_changed_at' => now(),
        ]);

        Sanctum::actingAs($employer);

        $this->getJson('/api/v1/jobs/applications/received')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.job.title', 'Delivery Driver')
            ->assertJsonPath('data.0.applicant.id', $secondApplicant->id)
            ->assertJsonPath('data.0.is_new', true)
            ->assertJsonPath('meta.new_count', 2)
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.status_counts.submitted', 2);

        $this->getJson('/api/v1/jobs/meta')
            ->assertOk()
            ->assertJsonPath('data.received_count', 2)
            ->assertJsonPath('data.new_received_count', 2);

        // The "new application" notification opens the employer applicant list.
        $notification = UserNotification::query()
            ->where('user_id', $employer->id)
            ->where('type', 'job.application_received')
            ->latest('id')
            ->first();

        $this->assertNotNull($notification);
        $this->assertSame('job-applicants', NotificationTarget::for($notification)['screen']);

        // Opening an application marks it reviewed for the inbox.
        $this->getJson('/api/v1/jobs/applications/'.$firstApplicationId)
            ->assertOk()
            ->assertJsonPath('data.is_new', false);

        $this->assertNotNull(JobApplication::query()->findOrFail($firstApplicationId)->employer_viewed_at);

        $this->getJson('/api/v1/jobs/applications/received?unread=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.new_count', 1);

        // Per-posting and status filters narrow the same inbox.
        $this->getJson('/api/v1/jobs/applications/received?job_id='.$warehouse->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $firstApplicationId);

        $this->patchJson('/api/v1/jobs/applications/'.(int) JobApplication::query()
            ->where('job_posting_id', $driver->id)
            ->value('id'), [
                'status' => JobApplication::STATUS_SHORTLISTED,
            ])
            ->assertOk();

        $this->getJson('/api/v1/jobs/applications/received?status=shortlisted')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.job.id', $driver->id);

        // Another employer only sees applications on their own postings.
        Sanctum::actingAs($otherEmployer);

        $this->getJson('/api/v1/jobs/applications/received')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.job.id', $foreign->id);
    }

    public function test_jobs_can_be_posted_on_behalf_of_a_managed_business(): void
    {
        config(['atutu.jobs.posting_fee' => 0]);

        $owner = User::factory()->create();
        $business = $this->business($owner);

        Sanctum::actingAs($owner);

        $meta = $this->getJson('/api/v1/jobs/meta')->assertOk()->json('data');
        $this->assertCount(1, $meta['businesses']);
        $this->assertSame($business->id, $meta['businesses'][0]['id']);

        $jobId = (int) $this->postJson('/api/v1/jobs', [
            'title' => 'Store Supervisor',
            'business_id' => $business->id,
            'category' => JobPosting::CATEGORY_SALES,
            'employment_type' => JobPosting::TYPE_FULL_TIME,
            'description' => 'Lead the shop floor.',
        ])
            ->assertCreated()
            ->assertJsonPath('data.company', $business->name)
            ->assertJsonPath('data.employer_type', 'business')
            ->assertJsonPath('data.business.id', $business->id)
            ->assertJsonPath('data.business.slug', $business->slug)
            ->assertJsonPath('data.is_mine', true)
            ->json('data.id');

        $this->assertDatabaseHas('job_postings', [
            'id' => $jobId,
            'user_id' => $owner->id,
            'business_id' => $business->id,
            'company' => $business->name,
        ]);

        $this->getJson('/api/v1/jobs/'.$jobId)
            ->assertOk()
            ->assertJsonPath('data.business.name', $business->name);

        $this->getJson('/api/v1/jobs')
            ->assertOk()
            ->assertJsonPath('data.0.employer_type', 'business')
            ->assertJsonPath('data.0.business.id', $business->id);

        $this->getJson('/api/v1/jobs/postings/mine')
            ->assertOk()
            ->assertJsonPath('data.0.business.id', $business->id);

        // Reposting keeps the same business employer.
        $copyId = (int) $this->postJson('/api/v1/jobs/'.$jobId.'/repost')
            ->assertCreated()
            ->assertJsonPath('data.business.id', $business->id)
            ->json('data.id');

        $this->assertSame(
            $business->id,
            JobPosting::query()->whereKey($copyId)->value('business_id'),
        );

        // Applications for a business posting still reach the managing user.
        $applicant = User::factory()->create();
        Sanctum::actingAs($applicant);

        $this->postJson('/api/v1/jobs/'.$jobId.'/apply')->assertCreated();

        Sanctum::actingAs($owner);

        $this->getJson('/api/v1/jobs/applications/received')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.job.business.id', $business->id);
    }

    public function test_personal_postings_remain_user_based(): void
    {
        config(['atutu.jobs.posting_fee' => 0]);

        $employer = User::factory()->create();

        Sanctum::actingAs($employer);

        $jobId = (int) $this->postJson('/api/v1/jobs', [
            'title' => 'Freelance Designer',
            'company' => 'Nay Lin Studio',
            'category' => JobPosting::CATEGORY_OTHER,
            'employment_type' => JobPosting::TYPE_CONTRACT,
            'description' => 'Design campaign artwork.',
        ])
            ->assertCreated()
            ->assertJsonPath('data.employer_type', 'user')
            ->assertJsonPath('data.business', null)
            ->json('data.id');

        $this->assertDatabaseHas('job_postings', [
            'id' => $jobId,
            'user_id' => $employer->id,
            'business_id' => null,
            'company' => 'Nay Lin Studio',
        ]);
    }

    public function test_posting_for_a_business_the_user_does_not_manage_is_forbidden(): void
    {
        config(['atutu.jobs.posting_fee' => 0]);

        $owner = User::factory()->create();
        $business = $this->business($owner);
        $stranger = User::factory()->create();

        Sanctum::actingAs($stranger);

        $this->assertSame([], $this->getJson('/api/v1/jobs/meta')->assertOk()->json('data.businesses'));

        $this->postJson('/api/v1/jobs', [
            'title' => 'Bartender',
            'business_id' => $business->id,
            'category' => JobPosting::CATEGORY_HOSPITALITY,
            'employment_type' => JobPosting::TYPE_PART_TIME,
            'description' => 'Mix drinks.',
        ])->assertForbidden();

        $this->assertSame(0, JobPosting::query()->count());
    }

    public function test_inactive_businesses_cannot_receive_new_postings(): void
    {
        config(['atutu.jobs.posting_fee' => 0]);

        $owner = User::factory()->create();
        $business = $this->business($owner, ['is_active' => false]);

        Sanctum::actingAs($owner);

        $this->assertSame([], $this->getJson('/api/v1/jobs/meta')->assertOk()->json('data.businesses'));

        $this->assertFieldError($this->postJson('/api/v1/jobs', [
            'title' => 'Night Clerk',
            'business_id' => $business->id,
            'category' => JobPosting::CATEGORY_OTHER,
            'employment_type' => JobPosting::TYPE_FULL_TIME,
            'description' => 'Cover the night desk.',
        ]), 'business_id');

        $this->assertSame(0, JobPosting::query()->count());
    }

    public function test_company_is_required_for_personal_postings(): void
    {
        config(['atutu.jobs.posting_fee' => 0]);

        $employer = User::factory()->create();

        Sanctum::actingAs($employer);

        $this->assertFieldError($this->postJson('/api/v1/jobs', [
            'title' => 'Cashier',
            'category' => JobPosting::CATEGORY_OTHER,
            'employment_type' => JobPosting::TYPE_FULL_TIME,
            'description' => 'Handle the till.',
        ]), 'company');

        $this->assertSame(0, JobPosting::query()->count());
    }
}
