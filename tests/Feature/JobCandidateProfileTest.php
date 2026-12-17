<?php

namespace Tests\Feature;

use App\Modules\Jobs\Models\JobCandidateExperience;
use App\Modules\Jobs\Models\JobCandidateProfile;
use App\Modules\Jobs\Models\JobPosting;
use App\Modules\Jobs\Models\JobRecentView;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class JobCandidateProfileTest extends TestCase
{
    use RefreshDatabase;

    /** Smallest body finfo still reports as application/pdf. */
    private const MINIMAL_PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'atutu.jobs.posting_fee' => 0,
            'atutu.jobs.renew_fee' => 0,
            'atutu.jobs.featured_fee' => 0,
        ]);
    }

    public function test_profile_update_stores_headline_skills_and_open_to_work(): void
    {
        $member = User::factory()->create();
        Sanctum::actingAs($member);

        $this->getJson('/api/v1/jobs/profile')
            ->assertOk()
            ->assertJsonPath('data', null)
            ->assertJsonPath('meta.workplace_types.2.value', JobPosting::WORKPLACE_ONSITE)
            ->assertJsonPath('meta.resume_extensions.0', 'pdf')
            ->assertJsonPath('meta.activity.viewed_jobs', 0);

        $this->patchJson('/api/v1/jobs/profile', [
            'headline' => 'Laravel developer who ships on Fridays',
            'location' => 'Yangon',
            'about' => 'Eight years of backends for retail and logistics.',
            'skills' => ['php', 'laravel', 'mysql', 'PHP'],
            'links' => [['label' => 'Portfolio', 'url' => 'example.dev']],
            'open_to_work' => true,
            'is_discoverable' => true,
            'open_to_categories' => [JobPosting::CATEGORY_TECHNOLOGY],
            'open_to_types' => [JobPosting::TYPE_FULL_TIME],
            'open_to_workplaces' => [JobPosting::WORKPLACE_HYBRID, JobPosting::WORKPLACE_REMOTE],
            'salary_expectation_min' => 900000,
            'salary_expectation_max' => 1400000,
        ])
            ->assertOk()
            ->assertJsonPath('data.headline', 'Laravel developer who ships on Fridays')
            ->assertJsonPath('data.skills', ['php', 'laravel', 'mysql'])
            ->assertJsonPath('data.links.0.url', 'https://example.dev')
            ->assertJsonPath('data.open_to_work', true)
            ->assertJsonPath('data.open_to.workplaces', ['hybrid', 'remote'])
            ->assertJsonPath('data.open_to.salary_min', 900000);

        $this->patchJson('/api/v1/jobs/profile', [
            'salary_expectation_min' => 2000000,
            'salary_expectation_max' => 1000000,
        ])->assertStatus(422);

        $this->patchJson('/api/v1/jobs/profile', [
            'open_to_workplaces' => ['floating'],
        ])->assertStatus(422);

        $this->assertDatabaseHas('job_candidate_profiles', [
            'user_id' => $member->id,
            'open_to_work' => true,
            'is_discoverable' => true,
        ]);
    }

    public function test_resume_upload_replaces_the_previous_file(): void
    {
        Storage::fake('local');

        $member = User::factory()->create();
        Sanctum::actingAs($member);

        $this->post('/api/v1/jobs/profile/resume', [
            'resume' => UploadedFile::fake()->create('cv.pdf', 120, 'application/pdf'),
        ])
            ->assertOk()
            ->assertJsonPath('data.resume.name', 'cv.pdf')
            ->assertJsonStructure(['data' => ['resume' => ['name', 'uploaded_at', 'url']]]);

        $stored = JobCandidateProfile::query()->where('user_id', $member->id)->firstOrFail();

        $this->assertTrue($stored->hasResume());
        $this->assertStringStartsWith('job-resumes/'.$member->id.'/', (string) $stored->resume_path);
        Storage::disk('local')->assertExists((string) $stored->resume_path);

        $download = $this->getJson('/api/v1/jobs/profile/resume')
            ->assertOk()
            ->assertJsonPath('data.name', 'cv.pdf')
            ->json('data');

        $this->assertStringContainsString('job-resumes/'.$member->id.'/', (string) $download['url']);

        $this->post('/api/v1/jobs/profile/resume', [
            'resume' => UploadedFile::fake()->create('cv-2025.docx', 90),
        ])
            ->assertOk()
            ->assertJsonPath('data.resume.name', 'cv-2025.docx');

        $this->assertSame(
            1,
            JobCandidateProfile::query()->where('user_id', $member->id)->count(),
        );
        $this->assertSame(
            1,
            collect(Storage::disk('local')->allFiles())
                ->filter(fn (string $file) => str_starts_with($file, 'job-resumes/'))
                ->count(),
        );

        $this->post('/api/v1/jobs/profile/resume', [
            'resume' => UploadedFile::fake()->create('notes.txt', 10, 'text/plain'),
        ])->assertStatus(422);

        $this->deleteJson('/api/v1/jobs/profile/resume')->assertOk();

        $this->assertNull(
            JobCandidateProfile::query()->where('user_id', $member->id)->value('resume_path'),
        );

        $this->getJson('/api/v1/jobs/profile/resume')->assertNotFound();
    }

    public function test_resume_link_serves_the_private_file_from_the_local_disk(): void
    {
        $member = User::factory()->create();
        $root = sys_get_temp_dir().'/atutu-job-resumes-'.Str::random(8);

        config(['filesystems.disks.local.root' => $root]);

        Sanctum::actingAs($member);

        // Real bytes matter: the serve route sniffs the body, and a zero-byte
        // fake would answer application/x-empty rather than the PDF the member
        // actually uploaded.
        $this->post('/api/v1/jobs/profile/resume', [
            'resume' => UploadedFile::fake()->createWithContent('cv.pdf', self::MINIMAL_PDF),
        ])->assertOk();

        $url = (string) $this->getJson('/api/v1/jobs/profile/resume')->assertOk()->json('data.url');

        $this->assertStringContainsString('/storage/job-resumes/'.$member->id.'/', $url);

        $served = $this->get($url);
        $served->assertOk();

        $this->assertStringContainsString('pdf', (string) $served->headers->get('Content-Type'));

        // The link is signed: the same private path without a signature is not served.
        $path = (string) JobCandidateProfile::query()->where('user_id', $member->id)->value('resume_path');

        $this->get('/storage/'.$path)->assertForbidden();

        $this->app['files']->deleteDirectory($root);
    }

    public function test_experience_timeline_is_month_precise_and_links_known_companies(): void
    {
        $employer = User::factory()->create();
        Sanctum::actingAs($employer);

        $this->postJson('/api/v1/jobs', [
            'title' => 'Backend Engineer',
            'company' => 'City Mart Group',
            'category' => JobPosting::CATEGORY_TECHNOLOGY,
            'employment_type' => JobPosting::TYPE_FULL_TIME,
            'description' => 'Own the order services.',
        ])->assertCreated();

        $member = User::factory()->create();
        Sanctum::actingAs($member);

        $this->postJson('/api/v1/jobs/profile/experiences', [
            'title' => 'Senior Engineer',
            'company' => 'City Mart Group',
            'starts_at' => '2021-03-17',
            'is_current' => true,
            'description' => 'Led the checkout rewrite.',
        ])
            ->assertCreated()
            ->assertJsonPath('data.experiences.0.starts_at', '2021-03-01')
            ->assertJsonPath('data.experiences.0.is_current', true)
            ->assertJsonPath('data.experiences.0.company_page.name', 'City Mart Group');

        $experienceId = (int) $this->getJson('/api/v1/jobs/profile')->json('data.experiences.0.id');

        $this->assertNotNull(JobCandidateExperience::query()->where('id', $experienceId)->value('job_company_id'));

        $this->postJson('/api/v1/jobs/profile/experiences', [
            'title' => 'Intern',
            'company' => 'Unknown Startup Labs',
            'starts_at' => '2019-01-05',
            'ends_at' => '2019-06-20',
        ])
            ->assertCreated()
            ->assertJsonPath('data.experiences.1.company_id', null);

        $this->assertNull(
            JobCandidateExperience::query()->where('company', 'Unknown Startup Labs')->value('job_company_id'),
        );

        $this->postJson('/api/v1/jobs/profile/experiences', [
            'title' => 'Backdated',
            'company' => 'City Mart Group',
            'starts_at' => '2024-05-01',
            'ends_at' => '2023-01-01',
        ])->assertStatus(422);

        $this->postJson('/api/v1/jobs/profile/experiences', [
            'title' => 'No dates',
            'company' => 'City Mart Group',
        ])->assertStatus(422);

        $this->patchJson('/api/v1/jobs/profile/experiences/'.$experienceId, [
            'title' => 'Staff Engineer',
            'company' => 'City Mart Group',
            'starts_at' => '2021-03-01',
            'ends_at' => '2024-08-30',
            'is_current' => false,
        ])
            ->assertOk()
            ->assertJsonPath('data.experiences.0.title', 'Staff Engineer')
            ->assertJsonPath('data.experiences.0.ends_at', '2024-08-01')
            ->assertJsonPath('data.experiences.0.is_current', false);

        $this->deleteJson('/api/v1/jobs/profile/experiences/'.$experienceId)
            ->assertOk()
            ->assertJsonPath('data.deleted', true);

        $this->assertDatabaseMissing('job_candidate_experiences', ['id' => $experienceId]);

        $this->postJson('/api/v1/jobs/profile/educations', [
            'school' => 'Technological University, Yangon',
            'degree' => 'BEng',
            'field' => 'Computer Science',
            'start_year' => 2012,
            'end_year' => 2016,
        ])
            ->assertCreated()
            ->assertJsonPath('data.educations.0.school', 'Technological University, Yangon');

        $this->postJson('/api/v1/jobs/profile/educations', [
            'school' => 'Yangon University',
            'start_year' => 2018,
            'end_year' => 2016,
        ])->assertStatus(422);
    }

    public function test_talent_search_is_limited_to_opted_in_members_and_employers(): void
    {
        $employer = User::factory()->create();
        $visible = User::factory()->create(['name' => 'Thura Aung']);
        $hidden = User::factory()->create(['name' => 'Nay Lin']);

        Sanctum::actingAs($employer);
        $this->getJson('/api/v1/jobs/candidates')->assertForbidden();

        $this->postJson('/api/v1/jobs', [
            'title' => 'Backend Engineer',
            'company' => 'City Mart Group',
            'category' => JobPosting::CATEGORY_TECHNOLOGY,
            'employment_type' => JobPosting::TYPE_FULL_TIME,
            'description' => 'Own the order services.',
        ])->assertCreated();

        foreach ([$visible, $hidden] as $index => $member) {
            Sanctum::actingAs($member);

            $this->patchJson('/api/v1/jobs/profile', [
                'headline' => $index === 0 ? 'Laravel developer' : 'Hidden accountant',
                'location' => 'Yangon',
                'skills' => ['laravel'],
                'open_to_work' => true,
                'is_discoverable' => $index === 0,
                'open_to_categories' => [JobPosting::CATEGORY_TECHNOLOGY],
            ])->assertOk();
        }

        Sanctum::actingAs($employer);

        $results = $this->getJson('/api/v1/jobs/candidates?q=laravel')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->json('data');

        $this->assertSame($visible->id, $results[0]['user_id']);
        $this->assertSame('Thura Aung', $results[0]['user']['name']);
        $this->assertArrayNotHasKey('resume', $results[0]);

        $this->getJson('/api/v1/jobs/candidates?skill=Laravel')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->getJson('/api/v1/jobs/candidates?skill=laravel&workplace=remote')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->getJson('/api/v1/jobs/candidates?category=technology&has_resume=1')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        Sanctum::actingAs($visible);
        $this->getJson('/api/v1/jobs/candidates/'.$hidden->id)->assertNotFound();

        $this->getJson('/api/v1/jobs/candidates/'.$employer->id)->assertNotFound();
    }

    public function test_viewing_a_job_records_a_recent_view_and_feeds_recommendations(): void
    {
        $employer = User::factory()->create();
        $member = User::factory()->create();

        Sanctum::actingAs($employer);

        $postingId = (int) $this->postJson('/api/v1/jobs', [
            'title' => 'Backend Engineer',
            'company' => 'City Mart Group',
            'category' => JobPosting::CATEGORY_TECHNOLOGY,
            'employment_type' => JobPosting::TYPE_FULL_TIME,
            'skills' => ['php', 'laravel'],
            'description' => 'Own the order services.',
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($member);

        $this->getJson('/api/v1/jobs/'.$postingId)
            ->assertOk()
            ->assertJsonPath('data.views_count', 1);

        $this->assertDatabaseHas('job_recent_views', [
            'user_id' => $member->id,
            'job_posting_id' => $postingId,
        ]);

        $this->patchJson('/api/v1/jobs/profile', [
            'headline' => 'PHP developer',
            'skills' => ['php', 'laravel'],
            'open_to_categories' => [JobPosting::CATEGORY_TECHNOLOGY],
        ])->assertOk();

        $recommended = $this->getJson('/api/v1/jobs/recommended')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->json('data.0');

        $this->assertSame($postingId, $recommended['id']);
        $this->assertGreaterThan(0, $recommended['match_score']);
        $this->assertSame('2 skills on your profile', $recommended['match_reason']);

        $this->getJson('/api/v1/jobs/profile')
            ->assertOk()
            ->assertJsonPath('meta.activity.viewed_jobs', 1);

        $this->getJson('/api/v1/jobs/'.$postingId)->assertOk();

        $this->assertSame(1, JobRecentView::query()->count());
    }
}
