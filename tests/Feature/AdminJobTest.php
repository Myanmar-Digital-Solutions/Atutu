<?php

namespace Tests\Feature;

use App\Modules\Jobs\Models\JobApplication;
use App\Modules\Jobs\Models\JobPosting;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminJobTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_bulk_close_feature_extend_reopen_and_delete_postings(): void
    {
        $admin = User::factory()->admin()->create();
        $open = $this->job();
        $closing = $this->job(['is_active' => false]);
        $expired = $this->job(['is_active' => false, 'expires_at' => now()->subDay()]);

        $this->actingAs($admin);

        $this->post(route('admin.jobs.bulk'), ['action' => 'close', 'ids' => [$open->id]])
            ->assertRedirect();
        $this->assertFalse($open->refresh()->is_active);

        $this->post(route('admin.jobs.bulk'), ['action' => 'feature', 'ids' => [$open->id, $closing->id]])
            ->assertRedirect();
        $this->assertTrue($open->refresh()->is_featured);
        $this->assertTrue($closing->refresh()->is_featured);

        $this->post(route('admin.jobs.bulk'), ['action' => 'extend', 'ids' => [$open->id]])
            ->assertRedirect();
        $this->assertTrue($open->refresh()->expires_at->isAfter(now()->addDays(20)));

        $this->post(route('admin.jobs.bulk'), ['action' => 'reopen', 'ids' => [$expired->id]])
            ->assertRedirect();
        $expired->refresh();
        $this->assertTrue($expired->is_active);
        $this->assertTrue($expired->expires_at->isFuture());

        $application = $this->application($open);

        $this->post(route('admin.jobs.bulk'), ['action' => 'delete', 'ids' => [$open->id]])
            ->assertRedirect();
        $this->assertDatabaseMissing('job_postings', ['id' => $open->id]);
        $this->assertDatabaseMissing('job_applications', ['id' => $application->id]);
    }

    public function test_admin_can_edit_a_job_posting(): void
    {
        $admin = User::factory()->admin()->create();
        $job = $this->job();

        $this->actingAs($admin);

        $this->get(route('admin.jobs.edit', $job))
            ->assertOk()
            ->assertSee($job->title);

        $this->put(route('admin.jobs.update', $job), [
            'title' => 'Senior Flutter Engineer',
            'company' => 'Atutu Labs',
            'category' => JobPosting::CATEGORY_TECHNOLOGY,
            'employment_type' => JobPosting::TYPE_CONTRACT,
            'location' => 'Mandalay',
            'description' => 'Updated description.',
            'requirements' => 'Updated requirements.',
            'salary_min' => 800000,
            'salary_max' => 1200000,
            'currency' => 'att',
            'is_remote' => '1',
            'contact_email' => 'jobs@atutu.example',
            'contact_phone' => '+959123456789',
            'apply_url' => 'https://atutu.example/jobs/senior-flutter',
            'expires_at' => now()->addDays(20)->format('Y-m-d\TH:i'),
            'is_featured' => '1',
            'is_active' => '1',
        ])->assertRedirect(route('admin.jobs.show', $job));

        $job->refresh();

        $this->assertSame('Senior Flutter Engineer', $job->title);
        $this->assertSame('ATT', $job->currency);
        $this->assertTrue($job->is_remote);
        $this->assertTrue($job->is_featured);
        $this->assertSame(JobPosting::TYPE_CONTRACT, $job->employment_type);
    }

    public function test_admin_edit_rejects_an_unknown_category(): void
    {
        $admin = User::factory()->admin()->create();
        $job = $this->job();

        $this->actingAs($admin)
            ->put(route('admin.jobs.update', $job), [
                'title' => $job->title,
                'company' => $job->company,
                'category' => 'bogus',
                'employment_type' => $job->employment_type,
                'currency' => 'ATT',
            ])
            ->assertSessionHasErrors('category');
    }

    public function test_admin_can_review_and_update_applications(): void
    {
        $admin = User::factory()->admin()->create();
        $job = $this->job(['title' => 'Admin Application Role']);
        $applicant = User::factory()->create();
        $application = $this->application($job, ['user_id' => $applicant->id]);

        $this->actingAs($admin);

        $this->get(route('admin.jobs.show', $job))
            ->assertOk()
            ->assertSee($applicant->email);

        $this->get(route('admin.jobs.applications.index'))
            ->assertOk()
            ->assertSee($applicant->email)
            ->assertSee('Admin Application Role');

        $this->post(route('admin.jobs.applications.status', [$job, $application]), [
            'status' => JobApplication::STATUS_SHORTLISTED,
        ])->assertRedirect();

        $this->assertDatabaseHas('job_applications', [
            'id' => $application->id,
            'status' => JobApplication::STATUS_SHORTLISTED,
        ]);

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $applicant->id,
            'type' => 'job.application_status',
        ]);

        $this->get(route('admin.jobs.applications.index', ['status' => JobApplication::STATUS_SHORTLISTED]))
            ->assertOk()
            ->assertSee($applicant->email);

        $this->get(route('admin.jobs.applications.export', ['job' => $job->id]))
            ->assertOk();
    }

    public function test_application_status_cannot_be_changed_through_another_posting(): void
    {
        $admin = User::factory()->admin()->create();
        $job = $this->job();
        $otherJob = $this->job(['title' => 'Other Admin Role']);
        $application = $this->application($otherJob);

        $this->actingAs($admin)
            ->post(route('admin.jobs.applications.status', [$job, $application]), [
                'status' => JobApplication::STATUS_HIRED,
            ])
            ->assertNotFound();

        $this->assertDatabaseHas('job_applications', [
            'id' => $application->id,
            'status' => JobApplication::STATUS_SUBMITTED,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function job(array $attributes = []): JobPosting
    {
        return JobPosting::query()->create(array_merge([
            'title' => 'Admin Job Engineer',
            'slug' => 'admin-job-'.uniqid(),
            'company' => 'Atutu Works',
            'category' => JobPosting::CATEGORY_TECHNOLOGY,
            'location' => 'Yangon',
            'employment_type' => JobPosting::TYPE_FULL_TIME,
            'description' => 'Build things.',
            'requirements' => 'Ship things.',
            'salary_min' => 500000,
            'salary_max' => 900000,
            'currency' => 'ATT',
            'is_active' => true,
            'is_featured' => false,
        ], $attributes));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function application(JobPosting $job, array $attributes = []): JobApplication
    {
        return JobApplication::query()->create(array_merge([
            'job_posting_id' => $job->id,
            'user_id' => User::factory()->create()->id,
            'cover_letter' => 'I would like this role.',
            'status' => JobApplication::STATUS_SUBMITTED,
        ], $attributes));
    }
}
