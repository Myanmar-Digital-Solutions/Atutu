<?php

namespace Tests\Feature;

use App\Modules\Jobs\Models\JobApplication;
use App\Modules\Jobs\Models\JobApplicationEvent;
use App\Modules\Jobs\Models\JobPosting;
use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class JobPipelineTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Where a shortlisted candidate may be dragged next.
     */
    private const SHORTLISTED_NEXT = ['interviewed', 'offer', 'rejected', 'reviewing'];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'atutu.jobs.posting_fee' => 0,
            'atutu.jobs.renew_fee' => 0,
            'atutu.jobs.featured_fee' => 0,
            'atutu.limits.job_writes' => 500,
            'atutu.limits.job_applications' => 500,
        ]);
    }

    /**
     * @return array{0: int, 1: User, 2: int} the posting id, its employer and the applicant
     */
    private function jobWithApplicant(array $postingAttributes = []): array
    {
        $employer = User::factory()->create(['name' => 'Employer One']);
        $applicant = User::factory()->create(['name' => 'Candidate One']);

        Sanctum::actingAs($employer);

        $jobId = (int) $this->postJson('/api/v1/jobs', array_merge([
            'title' => 'Backend Engineer',
            'company' => 'City Mart Group',
            'category' => JobPosting::CATEGORY_TECHNOLOGY,
            'employment_type' => JobPosting::TYPE_FULL_TIME,
            'description' => 'Own the order services.',
            'easy_apply' => true,
        ], $postingAttributes))->assertCreated()->json('data.id');

        Sanctum::actingAs($applicant);

        $this->postJson('/api/v1/jobs/'.$jobId.'/apply', [])
            ->assertCreated()
            ->assertJsonPath('data.applied_via', 'profile');

        return [$jobId, $employer, $applicant];
    }

    public function test_the_board_groups_applicants_into_columns(): void
    {
        Storage::fake('local');

        [$jobId, $employer, $first] = $this->jobWithApplicant();

        $others = [];

        foreach (['Second', 'Third'] as $name) {
            $others[] = User::factory()->create(['name' => 'Candidate '.$name]);
        }

        Sanctum::actingAs($others[0]);
        $rejectedApplication = $this->postJson('/api/v1/jobs/'.$jobId.'/apply', [])->assertCreated()->json('data.id');

        Sanctum::actingAs($others[1]);
        $withdrawnApplication = $this->postJson('/api/v1/jobs/'.$jobId.'/apply', [])
            ->assertCreated()
            ->json('data.id');

        Sanctum::actingAs($others[1]);
        $this->postJson('/api/v1/jobs/applications/'.$withdrawnApplication.'/withdraw', [])->assertOk();

        Sanctum::actingAs($first);

        $firstApplication = (int) $this->getJson('/api/v1/jobs/applications/mine')
            ->assertOk()
            ->assertJsonPath('data.0.applied_via', 'profile')
            ->json('data.0.id');

        Sanctum::actingAs($employer);
        $this->postJson('/api/v1/jobs/applications/'.$firstApplication.'/stage', ['stage' => 'shortlisted'])->assertOk();
        $this->postJson('/api/v1/jobs/applications/'.$rejectedApplication.'/stage', ['stage' => 'rejected'])->assertOk();

        // The board is the employer's console, not a public page.
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/v1/jobs/'.$jobId.'/pipeline')->assertForbidden();
        $this->getJson('/api/v1/jobs/'.$jobId.'/insights')->assertForbidden();

        Sanctum::actingAs($employer);

        $board = $this->getJson('/api/v1/jobs/'.$jobId.'/pipeline')
            ->assertOk()
            ->json();

        $this->assertSame($jobId, $board['meta']['job']['id']);
        $this->assertTrue($board['meta']['job']['easy_apply']);

        $stages = collect($board['data']['stages'])->keyBy('status');

        $this->assertSame(
            ['submitted', 'reviewing', 'shortlisted', 'interviewed', 'offer', 'hired'],
            array_column($board['data']['stages'], 'status'),
        );
        $this->assertSame('Applied', $stages['submitted']['label']);
        $this->assertSame('Screening', $stages['reviewing']['label']);
        $this->assertSame(0, $stages['submitted']['count']);
        $this->assertSame(1, $stages['shortlisted']['count']);

        $card = $stages['shortlisted']['applications'][0];

        $this->assertSame($firstApplication, $card['id']);
        $this->assertSame($first->id, $card['applicant']['id']);
        $this->assertSame('Candidate One', $card['applicant']['name']);
        $this->assertSame('profile', $card['applied_via']);
        $this->assertTrue($card['is_new']);
        $this->assertFalse($card['has_resume']);
        $this->assertSame(self::SHORTLISTED_NEXT, $card['next_stages']);

        $other = collect($board['data']['other'])->keyBy('status');

        $this->assertSame(1, $other['rejected']['count']);
        $this->assertSame('Rejected', $other['rejected']['label']);
        $this->assertSame(1, $other['withdrawn']['count']);
        $this->assertSame('Withdrew', $other['withdrawn']['label']);
        $this->assertArrayNotHasKey('applications', $other['rejected']);

        $this->assertSame(
            ['applicants' => 3, 'new' => 3, 'easy_apply' => 3],
            $board['data']['totals'],
        );

        $transitionMap = collect($board['meta']['stages'])->keyBy('value');

        $this->assertCount(count(JobApplication::STATUSES), $transitionMap);
        $this->assertSame(self::SHORTLISTED_NEXT, $transitionMap['shortlisted']['next']);
        $this->assertSame([], $transitionMap['hired']['next']);
        $this->assertSame([], $transitionMap['withdrawn']['next']);

        // Opening one application marks it read, which the board reflects.
        $this->getJson('/api/v1/jobs/applications/'.$firstApplication)
            ->assertOk()
            ->assertJsonPath('data.status', 'shortlisted');

        $after = $this->getJson('/api/v1/jobs/'.$jobId.'/pipeline')->assertOk()->json();

        $this->assertSame(2, $after['data']['totals']['new']);
        $this->assertFalse($after['data']['stages'][2]['applications'][0]['is_new']);

        // A single column still answers with the whole skeleton.
        $filtered = $this->getJson('/api/v1/jobs/'.$jobId.'/pipeline?status=withdrawn')
            ->assertOk()
            ->json();

        $this->assertCount(6, $filtered['data']['stages']);
        $this->assertSame(1, $filtered['data']['totals']['applicants']);
        $this->assertSame(1, collect($filtered['data']['other'])->firstWhere('status', 'withdrawn')['count']);

        $this->getJson('/api/v1/jobs/'.$jobId.'/pipeline?status=nope')->assertStatus(422);
    }

    public function test_a_candidate_only_moves_where_the_board_allows(): void
    {
        [$jobId, $employer, $applicant] = $this->jobWithApplicant();

        $applicationId = (int) $this->getJson('/api/v1/jobs/applications/mine')->assertOk()->json('data.0.id');

        Sanctum::actingAs($employer);

        $moved = $this->postJson('/api/v1/jobs/applications/'.$applicationId.'/stage', [
            'stage' => 'shortlisted',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', 'shortlisted')
            ->json();

        $this->assertSame(self::SHORTLISTED_NEXT, $moved['meta']['next_stages']);

        $timeline = $moved['data']['timeline'];
        $this->assertContains(
            ['type' => 'status', 'from_status' => 'submitted', 'to_status' => 'shortlisted'],
            array_map(
                fn (array $event): array => [
                    'type' => $event['type'],
                    'from_status' => $event['from_status'],
                    'to_status' => $event['to_status'],
                ],
                $timeline,
            ),
        );
        $this->assertSame('Shortlisted on the Atutu pipeline.', end($timeline)['message']);

        $statusNotice = UserNotification::query()
            ->where('type', 'job.application_status')
            ->where('user_id', $applicant->id)
            ->latest('id')
            ->firstOrFail();

        $this->assertSame('Application update: Shortlisted', $statusNotice->title);
        $this->assertStringContainsString('Backend Engineer', $statusNotice->body);

        // Hiring is two columns away and the board says so.
        $this->postJson('/api/v1/jobs/applications/'.$applicationId.'/stage', ['stage' => 'hired'])
            ->assertStatus(422)
            ->assertJsonPath('error.details.stage.0', 'A candidate cannot move from Shortlisted to Hired.');

        $this->postJson('/api/v1/jobs/applications/'.$applicationId.'/stage', ['stage' => 'archived'])
            ->assertStatus(422);

        // Re-dropping a card in the column it is already in is a no-op.
        $timelineCount = JobApplicationEvent::query()->where('job_application_id', $applicationId)->count();

        $this->postJson('/api/v1/jobs/applications/'.$applicationId.'/stage', ['stage' => 'shortlisted'])
            ->assertOk()
            ->assertJsonPath('data.status', 'shortlisted');

        $this->assertSame($timelineCount, JobApplicationEvent::query()->where('job_application_id', $applicationId)->count());

        // From here the walk to an offer is legal, and a note rides along.
        $this->postJson('/api/v1/jobs/applications/'.$applicationId.'/stage', [
            'stage' => 'interviewed',
            'note' => 'Passed the system design round.',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', 'interviewed');

        $this->postJson('/api/v1/jobs/applications/'.$applicationId.'/stage', ['stage' => 'offer'])
            ->assertOk()
            ->assertJsonPath('data.status', 'offer');

        $timeline = $this->getJson('/api/v1/jobs/applications/'.$applicationId)
            ->assertOk()
            ->json('data.timeline');

        $interview = collect($timeline)->firstWhere('to_status', 'interviewed');

        $this->assertSame('Passed the system design round.', $interview['message']);
        $this->assertSame('Employer One', $interview['actor']['name']);

        // The candidate may read the walk but not drive it.
        Sanctum::actingAs($applicant);

        $this->postJson('/api/v1/jobs/applications/'.$applicationId.'/stage', ['stage' => 'hired'])
            ->assertForbidden();

        $own = $this->getJson('/api/v1/jobs/applications/'.$applicationId)
            ->assertOk()
            ->assertJsonPath('data.status', 'offer')
            ->assertJsonStructure(['data' => ['id', 'status', 'timeline']])
            ->json('data');

        // The recruiter's working notes never cross over to the candidate.
        $this->assertArrayNotHasKey('tags', $own);
        $this->assertArrayNotHasKey('rating', $own);
    }

    public function test_tags_and_ratings_stay_on_the_employer_side(): void
    {
        [$jobId, $employer, $applicant] = $this->jobWithApplicant();

        $applicationId = (int) $this->getJson('/api/v1/jobs/applications/mine')->assertOk()->json('data.0.id');

        Sanctum::actingAs(User::factory()->create());
        $this->patchJson('/api/v1/jobs/applications/'.$applicationId.'/annotate', ['rating' => 5])->assertForbidden();

        Sanctum::actingAs($employer);

        $this->patchJson('/api/v1/jobs/applications/'.$applicationId.'/annotate', [])
            ->assertStatus(422)
            ->assertJsonPath('error.details.tags.0', 'Add a tag or a rating.');

        $annotated = $this->patchJson('/api/v1/jobs/applications/'.$applicationId.'/annotate', [
            'tags' => ['laravel', ' Laravel ', 'mysql', 'php'],
            'rating' => 4,
        ])
            ->assertOk()
            ->assertJsonPath('data.rating', 4)
            ->json('data');

        $this->assertSame(['Laravel', 'Mysql', 'Php'], $annotated['tags']);

        $this->patchJson('/api/v1/jobs/applications/'.$applicationId.'/annotate', ['rating' => 6])->assertStatus(422);

        $this->patchJson('/api/v1/jobs/applications/'.$applicationId.'/annotate', ['rating' => null])
            ->assertOk()
            ->assertJsonPath('data.rating', null);

        config(['atutu.jobs.pipeline.max_tags' => 2]);

        $this->patchJson('/api/v1/jobs/applications/'.$applicationId.'/annotate', [
            'tags' => ['one', 'two', 'three'],
        ])->assertStatus(422);

        $this->patchJson('/api/v1/jobs/applications/'.$applicationId.'/annotate', [
            'tags' => ['one', 'two'],
        ])
            ->assertOk()
            ->assertJsonPath('data.tags.1', 'Two');

        $events = JobApplicationEvent::query()
            ->where('job_application_id', $applicationId)
            ->where('type', JobApplicationEvent::TYPE_NOTE)
            ->orderBy('id')
            ->pluck('message')
            ->all();

        $this->assertSame('Candidate tags updated. Candidate rated 4/5.', $events[0]);
        $this->assertSame('Rating cleared.', $events[1]);

        // The board card carries what the employer tagged.
        $this->getJson('/api/v1/jobs/'.$jobId.'/pipeline')
            ->assertOk()
            ->assertJsonPath('data.stages.0.applications.0.tags.0', 'One')
            ->assertJsonPath('data.stages.0.applications.0.rating', null);

        Sanctum::actingAs($applicant);

        $mine = $this->getJson('/api/v1/jobs/applications/mine')->assertOk()->json('data.0');

        $this->assertArrayNotHasKey('tags', $mine);
        $this->assertArrayNotHasKey('rating', $mine);
    }

    public function test_messaging_an_applicant_opens_one_thread_between_the_same_pair(): void
    {
        [$jobId, $employer, $applicant] = $this->jobWithApplicant();

        $applicationId = (int) $this->getJson('/api/v1/jobs/applications/mine')->assertOk()->json('data.0.id');

        Sanctum::actingAs($employer);

        $opened = $this->postJson('/api/v1/jobs/applications/'.$applicationId.'/chat', [
            'note' => 'Could you walk me through the migration you led?',
        ])
            ->assertCreated()
            ->assertJsonPath('meta.created', true)
            ->assertJsonPath('meta.application.id', $applicationId)
            ->json('data');

        // The same pair reuses the thread instead of forking a new one.
        $again = $this->postJson('/api/v1/jobs/applications/'.$applicationId.'/chat', [])
            ->assertOk()
            ->assertJsonPath('meta.created', false)
            ->json('data');

        $this->assertSame($opened['id'], $again['id']);

        $notice = UserNotification::query()
            ->where('type', 'job.application_message')
            ->where('user_id', $applicant->id)
            ->latest('id')
            ->firstOrFail();

        $this->assertSame('Message about your application', $notice->title);
        $this->assertSame($applicationId, (int) $notice->data['job_application_id']);

        $this->assertSame(2, JobApplicationEvent::query()
            ->where('job_application_id', $applicationId)
            ->where('type', JobApplicationEvent::TYPE_MESSAGE)
            ->count());

        Sanctum::actingAs($applicant);

        $this->getJson('/api/v1/jobs/applications/'.$applicationId)
            ->assertOk()
            ->assertJsonPath('data.status', 'submitted');

        // Answering from the candidate side lands in the same conversation.
        $reply = $this->postJson('/api/v1/jobs/applications/'.$applicationId.'/chat', [
            'note' => 'Happy to — is Thursday fine?',
        ])
            ->assertOk()
            ->assertJsonPath('meta.created', false)
            ->json('data');

        $this->assertSame($opened['id'], $reply['id']);

        $this->assertSame(3, JobApplicationEvent::query()
            ->where('job_application_id', $applicationId)
            ->where('type', JobApplicationEvent::TYPE_MESSAGE)
            ->count());

        $this->assertSame(
            1,
            UserNotification::query()
                ->where('type', 'job.application_message')
                ->where('user_id', $employer->id)
                ->count(),
        );

        // Someone else cannot use the posting to reach the pair.
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/v1/jobs/applications/'.$applicationId.'/chat', [])->assertForbidden();
    }

    public function test_insights_report_the_funnel_behind_a_posting(): void
    {
        Storage::fake('local');

        $employer = User::factory()->create();

        Sanctum::actingAs($employer);

        $jobId = (int) $this->postJson('/api/v1/jobs', [
            'title' => 'Backend Engineer',
            'company' => 'City Mart Group',
            'category' => JobPosting::CATEGORY_TECHNOLOGY,
            'employment_type' => JobPosting::TYPE_FULL_TIME,
            'description' => 'Own the order services.',
            'easy_apply' => true,
            'resume_required' => true,
        ])->assertCreated()->json('data.id');

        $surfer = User::factory()->create();
        $hired = User::factory()->create();

        // Two people look at the posting, one of them is openly job hunting.
        Sanctum::actingAs($surfer);
        $this->getJson('/api/v1/jobs/'.$jobId)->assertOk();
        $this->postJson('/api/v1/jobs/'.$jobId.'/save')->assertOk();

        Sanctum::actingAs($hired);
        $this->patchJson('/api/v1/jobs/profile', [
            'headline' => 'Laravel developer',
            'open_to_work' => true,
        ])->assertOk();
        $this->post('/api/v1/jobs/profile/resume', [
            'resume' => UploadedFile::fake()->create('cv.pdf', 40, 'application/pdf'),
        ])->assertOk();
        $this->getJson('/api/v1/jobs/'.$jobId)->assertOk();
        $this->postJson('/api/v1/jobs/'.$jobId.'/apply', [])
            ->assertCreated()
            ->assertJsonPath('data.resume.name', 'cv.pdf');

        Sanctum::actingAs($employer);

        $insights = $this->getJson('/api/v1/jobs/'.$jobId.'/insights')
            ->assertOk()
            ->assertJsonPath('meta.saved_count', 1)
            ->json('data');

        $this->assertSame(2, $insights['views_total']);
        $this->assertSame(2, $insights['viewers_last_week']);
        $this->assertSame(1, $insights['applicants_last_day']);
        $this->assertSame(1, $insights['resumes_received']);
        $this->assertSame(1, $insights['open_to_work_viewers']);

        // The board carries the same numbers so the console needs one call.
        $this->getJson('/api/v1/jobs/'.$jobId.'/pipeline')
            ->assertOk()
            ->assertJsonPath('data.insights.views_total', 2)
            ->assertJsonPath('data.insights.resumes_received', 1);

        Sanctum::actingAs($employer);
        $this->postJson('/api/v1/jobs/'.$jobId.'/close')->assertOk();

        $closed = $this->getJson('/api/v1/jobs/'.$jobId.'/pipeline')->assertOk()->json();

        $this->assertFalse($closed['meta']['job']['is_open']);
    }
}
