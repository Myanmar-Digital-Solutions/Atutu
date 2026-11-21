<?php

namespace Tests\Feature;

use App\Modules\Jobs\Models\JobCompany;
use App\Modules\Jobs\Models\JobCompanyFollow;
use App\Modules\Jobs\Models\JobPosting;
use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class JobCompanyPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'atutu.jobs.posting_fee' => 0,
            'atutu.jobs.renew_fee' => 0,
            'atutu.jobs.featured_fee' => 0,
        ]);
    }

    private function payload(array $attributes = []): array
    {
        return array_merge([
            'title' => 'Backend Engineer',
            'company' => 'City Mart Group',
            'category' => JobPosting::CATEGORY_TECHNOLOGY,
            'employment_type' => JobPosting::TYPE_FULL_TIME,
            'location' => 'Yangon',
            'description' => 'Own the order services and the reporting jobs.',
        ], $attributes);
    }

    public function test_publishing_resolves_one_company_page_per_company_name(): void
    {
        $employer = User::factory()->create();
        Sanctum::actingAs($employer);

        $first = $this->postJson('/api/v1/jobs', $this->payload())
            ->assertCreated()
            ->assertJsonPath('data.company', 'City Mart Group')
            ->json('data');

        $second = $this->postJson('/api/v1/jobs', $this->payload([
            'title' => 'Data Engineer',
            'workplace_type' => JobPosting::WORKPLACE_HYBRID,
            'seniority_level' => JobPosting::SENIORITY_MID_SENIOR,
        ]))
            ->assertCreated()
            ->json('data');

        $this->assertSame(1, JobCompany::query()->count());
        $this->assertSame($first['company_id'], $second['company_id']);

        $page = JobCompany::query()->firstOrFail();

        $this->assertSame('city-mart-group', $page->slug);
        $this->assertSame($employer->id, $page->created_by);
        $this->assertTrue($page->manages($employer));

        $this->assertDatabaseHas('job_postings', [
            'id' => $second['id'],
            'workplace_type' => JobPosting::WORKPLACE_HYBRID,
            'seniority_level' => JobPosting::SENIORITY_MID_SENIOR,
        ]);
    }

    public function test_following_a_company_notifies_the_follower_about_new_roles(): void
    {
        $employer = User::factory()->create();
        $member = User::factory()->create();

        Sanctum::actingAs($employer);
        $posting = $this->postJson('/api/v1/jobs', $this->payload())->assertCreated()->json('data');

        $companyId = (int) $posting['company_id'];

        Sanctum::actingAs($member);
        $this->postJson('/api/v1/jobs/companies/'.$companyId.'/follow')
            ->assertOk()
            ->assertJsonPath('data.following', true)
            ->assertJsonPath('data.followers_count', 1);

        $this->getJson('/api/v1/jobs/companies/'.$companyId)
            ->assertOk()
            ->assertJsonPath('data.is_following', true)
            ->assertJsonPath('data.open_postings_count', 1);

        $this->getJson('/api/v1/jobs/companies?following=1')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        Sanctum::actingAs($employer);
        $this->postJson('/api/v1/jobs', $this->payload(['title' => 'Platform Engineer']))
            ->assertCreated();

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $member->id,
            'type' => 'job.company_new_job',
        ]);

        Sanctum::actingAs($member);
        $this->deleteJson('/api/v1/jobs/companies/'.$companyId.'/follow')
            ->assertOk()
            ->assertJsonPath('data.followers_count', 0);

        $this->assertSame(0, JobCompanyFollow::query()->where('user_id', $member->id)->count());
    }

    public function test_silenced_follows_and_the_employer_itself_are_not_notified(): void
    {
        $employer = User::factory()->create();
        $member = User::factory()->create();

        Sanctum::actingAs($employer);
        $companyId = (int) $this->postJson('/api/v1/jobs', $this->payload())->assertCreated()->json('data.company_id');

        Sanctum::actingAs($member);
        $this->postJson('/api/v1/jobs/companies/'.$companyId.'/follow', ['notify' => false])->assertOk();

        Sanctum::actingAs($employer);
        $this->postJson('/api/v1/jobs', $this->payload(['title' => 'QA Engineer']))->assertCreated();

        $this->assertSame(0, UserNotification::query()->where('user_id', $member->id)->count());
    }

    public function test_only_the_managing_employer_may_edit_a_company_page(): void
    {
        $employer = User::factory()->create();
        $stranger = User::factory()->create();

        Sanctum::actingAs($employer);
        $companyId = (int) $this->postJson('/api/v1/jobs', $this->payload())->assertCreated()->json('data.company_id');

        Sanctum::actingAs($stranger);
        $this->patchJson('/api/v1/jobs/companies/'.$companyId, ['tagline' => 'Not my brand'])
            ->assertForbidden();

        Sanctum::actingAs($employer);
        $this->patchJson('/api/v1/jobs/companies/'.$companyId, [
            'tagline' => 'Retail for every Myanmar household',
            'description' => 'Groceries, general merchandise and banking.',
            'industry' => 'Retail',
            'company_size' => JobCompany::SIZE_5000_PLUS,
            'headquarters' => 'Yangon',
            'founded_year' => 1996,
            'website_url' => 'citymart.com.mm',
            'specialties' => ['Groceries', 'Retail media', 'Groceries'],
        ])
            ->assertOk()
            ->assertJsonPath('data.verified', false)
            ->assertJsonPath('data.website_url', 'https://citymart.com.mm')
            ->assertJsonPath('data.specialties.0', 'Groceries');

        $this->assertCount(2, JobCompany::query()->findOrFail($companyId)->specialties ?? []);

        $this->patchJson('/api/v1/jobs/companies/'.$companyId, ['founded_year' => 1200])
            ->assertStatus(422);
    }

    public function test_company_logo_is_stored_on_the_public_disk(): void
    {
        Storage::fake('public');

        $employer = User::factory()->create();
        Sanctum::actingAs($employer);

        $companyId = (int) $this->postJson('/api/v1/jobs', $this->payload())->assertCreated()->json('data.company_id');

        $this->postJson('/api/v1/jobs/companies/'.$companyId.'/media', [
            'image' => UploadedFile::fake()->image('logo.png', 200, 200),
        ])
            ->assertOk()
            ->assertJsonPath('data.slug', 'city-mart-group');

        $page = JobCompany::query()->findOrFail($companyId);

        $this->assertNotNull($page->logo_path);
        Storage::disk('public')->assertExists($page->logo_path);

        $this->getJson('/api/v1/jobs/companies')
            ->assertOk()
            ->assertJsonPath('data.0.open_postings_count', 1);
    }

    public function test_company_postings_endpoint_lists_only_that_company(): void
    {
        $employer = User::factory()->create();
        Sanctum::actingAs($employer);

        $companyId = (int) $this->postJson('/api/v1/jobs', $this->payload())->assertCreated()->json('data.company_id');
        $otherId = (int) $this->postJson('/api/v1/jobs', $this->payload([
            'title' => 'Barista',
            'company' => 'Coffee Bean Bureau',
        ]))->assertCreated()->json('data.company_id');

        $this->getJson('/api/v1/jobs/companies/'.$companyId.'/postings')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.company', 'City Mart Group');

        $this->getJson('/api/v1/jobs?company_id='.$otherId)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.company', 'Coffee Bean Bureau');

        $member = User::factory()->create();

        Sanctum::actingAs($member);
        $this->postJson('/api/v1/jobs/companies/'.$companyId.'/follow')->assertOk();

        Sanctum::actingAs($employer);
        $this->getJson('/api/v1/jobs/companies/'.$companyId.'/followers')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $member->id);

        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/v1/jobs/companies/'.$companyId.'/followers')
            ->assertForbidden();
    }

    public function test_workplace_filter_upgrades_legacy_remote_postings(): void
    {
        $employer = User::factory()->create();
        Sanctum::actingAs($employer);

        $this->postJson('/api/v1/jobs', $this->payload(['workplace_type' => JobPosting::WORKPLACE_REMOTE]))
            ->assertCreated();
        $this->postJson('/api/v1/jobs', $this->payload(['title' => 'On-site Role']))->assertCreated();

        // A row written before the workplace column existed still surfaces
        // under "remote" because is_remote is the legacy signal.
        $this->postJson('/api/v1/jobs', $this->payload([
            'title' => 'Legacy Remote Role',
            'is_remote' => true,
        ]))->assertCreated();

        JobPosting::query()
            ->where('title', 'Legacy Remote Role')
            ->update(['workplace_type' => JobPosting::WORKPLACE_ONSITE]);

        $this->getJson('/api/v1/jobs?workplace=remote')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->getJson('/api/v1/jobs?workplace=onsite')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'On-site Role');

        $legacy = JobPosting::query()->where('title', 'Legacy Remote Role')->firstOrFail();

        $this->getJson('/api/v1/jobs/'.$legacy->id)
            ->assertOk()
            ->assertJsonPath('data.workplace_type', JobPosting::WORKPLACE_REMOTE)
            ->assertJsonPath('data.is_remote', true);
    }

    public function test_admin_console_lists_and_moderates_company_pages(): void
    {
        $admin = User::factory()->admin()->create();
        $employer = User::factory()->create();

        Sanctum::actingAs($employer);
        $this->postJson('/api/v1/jobs', $this->payload())->assertCreated();

        $company = JobCompany::query()->where('name', 'City Mart Group')->firstOrFail();

        $this->actingAs($employer)
            ->get(route('admin.jobs.companies.index'))
            ->assertForbidden();

        $this->actingAs($admin);

        $this->get(route('admin.jobs.companies.index'))
            ->assertOk()
            ->assertSee('City Mart Group');

        // Distinct payloads so the admin dedupe window treats each click as
        // its own submission.
        $this->post(route('admin.jobs.companies.toggle', $company), ['step' => 'hide'])->assertRedirect();
        $this->assertFalse($company->refresh()->is_active);

        $this->post(route('admin.jobs.companies.toggle', $company), ['step' => 'publish'])->assertRedirect();
        $this->assertTrue($company->refresh()->is_active);

        $this->post(route('admin.jobs.companies.verify', $company), ['step' => 'grant'])->assertRedirect();
        $this->assertNotNull($company->refresh()->verified_at);

        $this->post(route('admin.jobs.companies.verify', $company), ['step' => 'revoke'])->assertRedirect();
        $this->assertNull($company->refresh()->verified_at);

        $this->get(route('admin.jobs.companies.index', ['status' => 'verified', 'industry' => 'Retail']))
            ->assertOk();
    }
}
