<?php

namespace Tests\Feature;

use App\Modules\Jobs\Models\JobApplication;
use App\Modules\Jobs\Models\JobApplicationAnswer;
use App\Modules\Jobs\Models\JobPosting;
use App\Modules\Jobs\Models\JobScreeningQuestion;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class JobEasyApplyTest extends TestCase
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

    /**
     * @return list<array<string, mixed>>
     */
    private function questions(): array
    {
        return [
            ['prompt' => 'Why this role?', 'type' => JobScreeningQuestion::TYPE_TEXT],
            [
                'prompt' => 'Where are you based?',
                'type' => JobScreeningQuestion::TYPE_CHOICE,
                'options' => ['remote', 'hybrid', 'onsite', 'remote'],
            ],
            ['prompt' => 'Can you start within a month?', 'type' => JobScreeningQuestion::TYPE_YES_NO],
            ['prompt' => 'Portfolio link', 'type' => JobScreeningQuestion::TYPE_TEXT, 'required' => false],
        ];
    }

    public function test_screening_questions_are_created_with_the_posting(): void
    {
        $employer = User::factory()->create();
        Sanctum::actingAs($employer);

        $job = $this->postJson('/api/v1/jobs', [
            'title' => 'Backend Engineer',
            'company' => 'City Mart Group',
            'category' => JobPosting::CATEGORY_TECHNOLOGY,
            'employment_type' => JobPosting::TYPE_FULL_TIME,
            'description' => 'Own the order services.',
            'easy_apply' => true,
            'resume_required' => true,
            'questions' => $this->questions(),
        ])
            ->assertCreated()
            ->assertJsonPath('data.easy_apply', true)
            ->assertJsonPath('data.resume_required', true)
            ->json('data');

        $this->assertSame(4, JobScreeningQuestion::query()->where('job_posting_id', $job['id'])->count());

        $listed = collect($this->getJson('/api/v1/jobs/'.$job['id'].'/questions')
            ->assertOk()
            ->assertJsonPath('meta.max', 8)
            ->assertJsonPath('meta.enabled', true)
            ->json('data'))
            ->keyBy('prompt');

        $this->assertSame('Why this role?', $listed['Why this role?']['prompt']);
        $this->assertSame(['Remote', 'Hybrid', 'Onsite'], $listed['Where are you based?']['options']);
        $this->assertSame(['yes', 'no'], $listed['Can you start within a month?']['options']);
        $this->assertTrue($listed['Why this role?']['required']);
        $this->assertFalse($listed['Portfolio link']['required']);

        // An external apply URL cannot coexist with Easy Apply.
        $withUrl = $this->postJson('/api/v1/jobs', [
            'title' => 'Field Engineer',
            'company' => 'City Mart Group',
            'category' => JobPosting::CATEGORY_LOGISTICS,
            'employment_type' => JobPosting::TYPE_CONTRACT,
            'description' => 'Deploy the handheld scanners.',
            'easy_apply' => true,
            'apply_url' => 'https://careers.example.com/field',
        ])->assertCreated()->json('data');

        $this->assertFalse($withUrl['easy_apply']);
        // Nothing is collected in-app once the employer points at their own
        // careers page, so a resume requirement cannot survive either.
        $this->assertFalse($withUrl['resume_required']);

        $this->getJson('/api/v1/jobs/'.$withUrl['id'])
            ->assertOk()
            ->assertJsonPath('meta.apply_options.via', 'external')
            ->assertJsonPath('meta.apply_options.easy_apply', false)
            ->assertJsonPath('meta.apply_options.apply_url', 'https://careers.example.com/field');

        $this->getJson('/api/v1/jobs/'.$job['id'])
            ->assertOk()
            ->assertJsonPath('meta.apply_options.via', 'profile')
            ->assertJsonCount(4, 'meta.apply_options.questions');
    }

    public function test_only_the_owner_may_rewrite_the_question_set(): void
    {
        config(['atutu.jobs.easy_apply.max_questions' => 2]);

        $employer = User::factory()->create();
        $stranger = User::factory()->create();

        Sanctum::actingAs($employer);

        $jobId = (int) $this->postJson('/api/v1/jobs', [
            'title' => 'Backend Engineer',
            'company' => 'City Mart Group',
            'category' => JobPosting::CATEGORY_TECHNOLOGY,
            'employment_type' => JobPosting::TYPE_FULL_TIME,
            'description' => 'Own the order services.',
            'easy_apply' => true,
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($stranger);
        $this->putJson('/api/v1/jobs/'.$jobId.'/questions', [
            'questions' => [['prompt' => 'Snoop?']],
        ])->assertForbidden();

        $this->getJson('/api/v1/jobs/'.$jobId.'/questions')->assertForbidden();

        Sanctum::actingAs($employer);

        $this->putJson('/api/v1/jobs/'.$jobId.'/questions', [
            'questions' => [
                ['prompt' => 'Notice period?', 'type' => JobScreeningQuestion::TYPE_CHOICE, 'options' => ['now']],
            ],
        ])->assertStatus(422);

        $this->putJson('/api/v1/jobs/'.$jobId.'/questions', [
            'questions' => [['prompt' => 'One'], ['prompt' => 'Two'], ['prompt' => 'Three']],
        ])->assertStatus(422);

        $this->putJson('/api/v1/jobs/'.$jobId.'/questions', [
            'questions' => [
                ['prompt' => 'Notice period?', 'type' => JobScreeningQuestion::TYPE_CHOICE, 'options' => ['immediate', 'two weeks', 'one month']],
                ['prompt' => 'Will you take the screening test?', 'type' => JobScreeningQuestion::TYPE_YES_NO],
            ],
        ])
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.1.options.0', 'yes')
            ->assertJsonPath('meta.max', 2);

        $this->assertSame(2, JobScreeningQuestion::query()->where('job_posting_id', $jobId)->count());
    }

    public function test_easy_apply_files_a_profile_snapshot_and_the_answers(): void
    {
        Storage::fake('local');

        $employer = User::factory()->create();
        $member = User::factory()->create();

        Sanctum::actingAs($employer);

        $jobId = (int) $this->postJson('/api/v1/jobs', [
            'title' => 'Backend Engineer',
            'company' => 'City Mart Group',
            'category' => JobPosting::CATEGORY_TECHNOLOGY,
            'employment_type' => JobPosting::TYPE_FULL_TIME,
            'skills' => ['php', 'laravel'],
            'description' => 'Own the order services.',
            'easy_apply' => true,
            'resume_required' => true,
            'questions' => $this->questions(),
        ])->assertCreated()->json('data.id');

        $questions = JobScreeningQuestion::query()
            ->where('job_posting_id', $jobId)
            ->orderBy('position')
            ->pluck('id');

        Sanctum::actingAs($member);

        $this->patchJson('/api/v1/jobs/profile', [
            'headline' => 'Laravel developer',
            'location' => 'Yangon',
            'skills' => ['php', 'laravel'],
        ])->assertOk();

        $this->postJson('/api/v1/jobs/profile/experiences', [
            'title' => 'Senior Engineer',
            'company' => 'City Mart Group',
            'starts_at' => '2021-03-01',
            'is_current' => true,
        ])->assertCreated();

        $this->post('/api/v1/jobs/profile/resume', [
            'resume' => UploadedFile::fake()->create('cv.pdf', 40, 'application/pdf'),
        ])->assertOk();

        $application = $this->postJson('/api/v1/jobs/'.$jobId.'/apply', [
            'cover_letter' => 'I have run this codebase in production for three years.',
            'answers' => [
                ['question_id' => $questions[0], 'value' => 'Because the order engine is the heart of the business.'],
                ['question_id' => $questions[1], 'value' => 'HYBRID'],
                ['question_id' => $questions[2], 'value' => true],
            ],
        ])
            ->assertCreated()
            ->assertJsonPath('data.applied_via', 'profile')
            ->assertJsonPath('data.resume.name', 'cv.pdf')
            ->json('data');

        $this->assertSame('Laravel developer', $application['profile_snapshot']['headline']);
        $this->assertSame('Senior Engineer', $application['profile_snapshot']['experience'][0]['title']);

        $this->assertSame(3, JobApplicationAnswer::query()->where('job_application_id', $application['id'])->count());

        Sanctum::actingAs($employer);

        $stored = $this->getJson('/api/v1/jobs/'.$jobId.'/applications')
            ->assertOk()
            ->json('data.0');

        $this->assertSame($application['id'], $stored['id']);
        $this->assertSame('Hybrid', collect($stored['answers'])->firstWhere('question_id', $questions[1])['answer']);
        $this->assertSame('yes', collect($stored['answers'])->firstWhere('question_id', $questions[2])['answer']);
        $this->assertCount(3, $stored['answers']);

        $this->putJson('/api/v1/jobs/'.$jobId.'/questions', [
            'questions' => [['prompt' => 'What is your notice period?']],
        ])->assertOk();

        // Rewriting the question set must not rewrite what candidates said:
        // their answers keep the prompt they were asked under.
        $this->getJson('/api/v1/jobs/'.$jobId.'/applications')
            ->assertOk()
            ->assertJsonCount(3, 'data.0.answers')
            ->assertJsonPath('data.0.answers.0.prompt', 'Why this role?')
            ->assertJsonPath('data.0.answers.1.prompt', 'Where are you based?');

        // The employer-side copy survives the candidate replacing their resume.
        $applicationRow = JobApplication::query()->findOrFail($application['id']);
        $this->assertStringStartsWith('job-applications/'.$application['id'].'/', (string) $applicationRow->resume_path);

        Sanctum::actingAs($member);

        $this->post('/api/v1/jobs/profile/resume', [
            'resume' => UploadedFile::fake()->create('cv-next.pdf', 50, 'application/pdf'),
        ])->assertOk();

        $this->assertSame(
            $applicationRow->resume_path,
            JobApplication::query()->findOrFail($application['id'])->resume_path,
        );
        $this->assertTrue(Storage::disk('local')->exists((string) $applicationRow->resume_path));
    }

    public function test_incomplete_applications_are_rejected_without_leaving_rows_behind(): void
    {
        Storage::fake('local');

        $employer = User::factory()->create();
        $member = User::factory()->create();

        Sanctum::actingAs($employer);

        $jobId = (int) $this->postJson('/api/v1/jobs', [
            'title' => 'Backend Engineer',
            'company' => 'City Mart Group',
            'category' => JobPosting::CATEGORY_TECHNOLOGY,
            'employment_type' => JobPosting::TYPE_FULL_TIME,
            'description' => 'Own the order services.',
            'easy_apply' => true,
            'resume_required' => true,
            'questions' => $this->questions(),
        ])->assertCreated()->json('data.id');

        $questions = JobScreeningQuestion::query()
            ->where('job_posting_id', $jobId)
            ->orderBy('position')
            ->pluck('id');

        Sanctum::actingAs($member);

        // No profile, no resume.
        $this->postJson('/api/v1/jobs/'.$jobId.'/apply', [
            'answers' => [
                ['question_id' => $questions[0], 'value' => 'Because.'],
                ['question_id' => $questions[1], 'value' => 'remote'],
                ['question_id' => $questions[2], 'value' => 'no'],
            ],
        ])->assertStatus(422)->assertJsonPath('error.details.resume.0', 'This employer requires a resume. Add one to your profile first.');

        $this->assertSame(0, JobApplication::query()->count());

        $this->post('/api/v1/jobs/profile/resume', [
            'resume' => UploadedFile::fake()->create('cv.pdf', 30, 'application/pdf'),
        ])->assertOk();

        // A required answer is missing.
        $this->postJson('/api/v1/jobs/'.$jobId.'/apply', [
            'answers' => [
                ['question_id' => $questions[1], 'value' => 'remote'],
                ['question_id' => $questions[2], 'value' => 'no'],
            ],
        ])->assertStatus(422)->assertJsonPath('error.details.answers.0', 'Answer "Why this role?" before you apply.');

        // An answer that is not on the list.
        $this->postJson('/api/v1/jobs/'.$jobId.'/apply', [
            'answers' => [
                ['question_id' => $questions[0], 'value' => 'Because.'],
                ['question_id' => $questions[1], 'value' => 'on the moon'],
                ['question_id' => $questions[2], 'value' => 'no'],
            ],
        ])->assertStatus(422);

        // A question that belongs to somebody else's posting.
        $this->postJson('/api/v1/jobs/'.$jobId.'/apply', [
            'answers' => [
                ['question_id' => 424242, 'value' => 'Because.'],
            ],
        ])->assertStatus(422);

        $this->assertSame(0, JobApplication::query()->count());

        $applied = $this->postJson('/api/v1/jobs/'.$jobId.'/apply', [
            'answers' => [
                ['question_id' => $questions[0], 'value' => 'Because the order engine matters.'],
                ['question_id' => $questions[1], 'value' => 'onsite'],
                ['question_id' => $questions[2], 'value' => 'yes'],
            ],
        ])
            ->assertCreated()
            ->assertJsonPath('data.applied_via', 'profile')
            ->json('data');

        $this->assertNull($applied['profile_snapshot']);

        $this->postJson('/api/v1/jobs/'.$jobId.'/apply', [
            'answers' => [
                ['question_id' => $questions[0], 'value' => 'Again.'],
                ['question_id' => $questions[1], 'value' => 'onsite'],
                ['question_id' => $questions[2], 'value' => 'yes'],
            ],
        ])->assertStatus(422)->assertJsonPath('error.details.job.0', 'You have already applied to this job.');

        $this->assertSame(1, JobApplication::query()->count());

        // An external job never asks for a profile application.
        $externalId = (int) $this->postJson('/api/v1/jobs', [
            'title' => 'Sales Executive',
            'company' => 'City Mart Group',
            'category' => JobPosting::CATEGORY_SALES,
            'employment_type' => JobPosting::TYPE_FULL_TIME,
            'description' => 'Sell the fleet plan.',
            'apply_url' => 'https://careers.example.com/sales',
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/v1/jobs/'.$externalId.'/apply', [])
            ->assertCreated()
            ->assertJsonPath('data.applied_via', 'manual')
            ->assertJsonPath('data.profile_snapshot', null);
    }
}
