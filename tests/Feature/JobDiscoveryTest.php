<?php

namespace Tests\Feature;

use App\Modules\Contacts\Models\Contact;
use App\Modules\Jobs\Models\JobApplication;
use App\Modules\Jobs\Models\JobPosting;
use App\Modules\Jobs\Models\JobSavedSearch;
use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Notifications\Support\NotificationTarget;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class JobDiscoveryTest extends TestCase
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

    private function publish(User $employer, array $attributes): int
    {
        Sanctum::actingAs($employer);

        return (int) $this->postJson('/api/v1/jobs', array_merge([
            'category' => JobPosting::CATEGORY_TECHNOLOGY,
            'employment_type' => JobPosting::TYPE_FULL_TIME,
            'location' => 'Yangon',
            'description' => 'Own the services behind checkout.',
        ], $attributes))->assertCreated()->json('data.id');
    }

    public function test_the_jobs_list_answers_to_every_facet(): void
    {
        $employer = User::factory()->create();

        $backend = $this->publish($employer, [
            'title' => 'Laravel Backend Engineer',
            'company' => 'Wave Money',
            'workplace_type' => JobPosting::WORKPLACE_REMOTE,
            'seniority_level' => JobPosting::SENIORITY_MID_SENIOR,
            'skills' => ['php', 'laravel'],
            'salary_min' => 800000,
            'salary_max' => 1200000,
        ]);

        $barista = $this->publish($employer, [
            'title' => 'Barista',
            'company' => 'Mann Mann Coffee',
            'category' => JobPosting::CATEGORY_HOSPITALITY,
            'employment_type' => JobPosting::TYPE_PART_TIME,
            'workplace_type' => JobPosting::WORKPLACE_ONSITE,
            'seniority_level' => JobPosting::SENIORITY_ENTRY,
            'location' => 'Mandalay',
        ]);

        $cityMart = $this->publish($employer, [
            'title' => 'Backend Engineer',
            'company' => 'City Mart Group',
            'workplace_type' => JobPosting::WORKPLACE_HYBRID,
            'seniority_level' => JobPosting::SENIORITY_MID_SENIOR,
            'easy_apply' => true,
        ]);

        $featured = $this->publish($employer, [
            'title' => 'Data Engineer',
            'company' => 'City Mart Group',
            'employment_type' => JobPosting::TYPE_CONTRACT,
            'workplace_type' => JobPosting::WORKPLACE_REMOTE,
        ]);

        $closing = $this->publish($employer, [
            'title' => 'Warehouse Supervisor',
            'company' => 'City Mart Group',
            'category' => JobPosting::CATEGORY_LOGISTICS,
            'workplace_type' => JobPosting::WORKPLACE_ONSITE,
        ]);

        Sanctum::actingAs($employer);
        $this->postJson('/api/v1/jobs/'.$featured.'/feature')->assertOk();
        $this->postJson('/api/v1/jobs/'.$closing.'/close')->assertOk();

        $member = User::factory()->create();
        Sanctum::actingAs($member);

        $this->postJson('/api/v1/jobs/'.$barista.'/apply', [])
            ->assertCreated();

        $all = $this->getJson('/api/v1/jobs')->assertOk()->json();

        $this->assertSame([$featured, $cityMart, $barista, $backend], array_column($all['data'], 'id'));
        // probe marker
        $this->assertTrue($all['data'][0]['is_featured']);
        $this->assertFalse($all['data'][1]['is_featured']);
        $this->assertEmpty($all['meta']['has_more']);

        $this->getJson('/api/v1/jobs?q=backend')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $cityMart);

        $this->getJson('/api/v1/jobs?workplace=remote')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $onsite = array_column($this->getJson('/api/v1/jobs?workplace=onsite')->assertOk()->json('data'), 'workplace_type');

        $this->assertNotEmpty($onsite);
        $this->assertSame([JobPosting::WORKPLACE_ONSITE], array_values(array_unique($onsite)));

        $this->getJson('/api/v1/jobs?seniority=mid_senior')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->getJson('/api/v1/jobs?easy_apply=1')
            ->assertOk()
            ->assertJsonPath('data.0.id', $cityMart);

        $this->getJson('/api/v1/jobs?featured=1')
            ->assertOk()
            ->assertJsonPath('data.0.id', $featured);

        $this->getJson('/api/v1/jobs?salary_min=1000000')
            ->assertOk()
            ->assertJsonPath('data.0.id', $backend);

        $this->getJson('/api/v1/jobs?exclude_applied=1')
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.id', $featured);

        $this->getJson('/api/v1/jobs?posted=1')
            ->assertOk()
            ->assertJsonCount(4, 'data');

        // Featured work still pins to the top of any ordering.
        $this->getJson('/api/v1/jobs?sort=salary&featured=0')
            ->assertOk()
            ->assertJsonPath('data.0.id', $backend);

        $this->getJson('/api/v1/jobs?category=nope')->assertStatus(422);

        $facets = $this->getJson('/api/v1/jobs/meta')->assertOk()->json('data.facets');

        $this->assertSame(
            ['remote' => 2, 'hybrid' => 1, 'onsite' => 1],
            collect($facets['workplace_types'])->pluck('count', 'value')->all(),
        );
        $this->assertSame(
            ['internship' => 0, 'entry' => 1, 'associate' => 0, 'mid_senior' => 2, 'director' => 0, 'executive' => 0],
            collect($facets['seniority_levels'])->pluck('count', 'value')->all(),
        );
        $this->assertSame('Mid-Senior level', $facets['seniority_levels'][3]['label']);
        $this->assertSame(1, $facets['easy_apply_count']);
        $this->assertSame(0, $facets['following_count']);
        $this->assertSame(
            ['City Mart Group' => 2, 'Wave Money' => 1, 'Mann Mann Coffee' => 1],
            collect($facets['companies'])->pluck('count', 'name')->all(),
        );

        // Following City Mart turns the same facet into a filter.
        $companyId = JobPosting::query()->findOrFail($cityMart)->job_company_id;

        $this->postJson('/api/v1/jobs/companies/'.$companyId.'/follow')->assertOk();

        $this->getJson('/api/v1/jobs?following=1')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $featured);

        $this->getJson('/api/v1/jobs/meta')
            ->assertOk()
            ->assertJsonPath('data.facets.following_count', 1);

        $this->getJson('/api/v1/jobs?company_id='.$companyId)
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }

    public function test_the_recommended_feed_explains_itself_and_skips_dead_ends(): void
    {
        $employer = User::factory()->create();
        $member = User::factory()->create();

        $laravel = $this->publish($employer, [
            'title' => 'Laravel Backend Engineer',
            'company' => 'Wave Money',
            'workplace_type' => JobPosting::WORKPLACE_REMOTE,
            'skills' => ['php', 'laravel', 'mysql'],
            'salary_min' => 900000,
            'salary_max' => 1400000,
            'easy_apply' => true,
        ]);

        $barista = $this->publish($employer, [
            'title' => 'Barista',
            'company' => 'Mann Mann Coffee',
            'category' => JobPosting::CATEGORY_HOSPITALITY,
            'workplace_type' => JobPosting::WORKPLACE_ONSITE,
        ]);

        $own = $this->publish($member, [
            'title' => 'Team Lead',
            'company' => 'My Own Shop',
        ]);

        Sanctum::actingAs($member);

        $this->patchJson('/api/v1/jobs/profile', [
            'headline' => 'PHP developer',
            'location' => 'Yangon',
            'skills' => ['php', 'laravel'],
            'open_to_categories' => [JobPosting::CATEGORY_TECHNOLOGY],
            'open_to_workplaces' => [JobPosting::WORKPLACE_REMOTE],
            'salary_expectation_min' => 1000000,
        ])->assertOk();

        $feed = $this->getJson('/api/v1/jobs/recommended')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->json('data');

        $this->assertSame($laravel, $feed[0]['id']);
        $this->assertSame('2 skills on your profile', $feed[0]['match_reason']);
        $this->assertGreaterThan($feed[1]['match_score'], $feed[0]['match_score']);
        $this->assertSame($barista, $feed[1]['id']);
        $this->assertSame('In Yangon', $feed[1]['match_reason']);

        // Applying removes a job from the feed; the member's own posting never shows.
        $this->postJson('/api/v1/jobs/'.$barista.'/apply', [])->assertCreated();

        $after = $this->getJson('/api/v1/jobs/recommended')->assertOk()->json('data');

        $this->assertSame([$laravel], array_column($after, 'id'));
        $this->assertNotContains($own, array_column($after, 'id'));

        $this->getJson('/api/v1/jobs/recommended?limit=1')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->getJson('/api/v1/jobs/recommended?limit=99')->assertStatus(422);
    }

    public function test_saved_searches_track_new_jobs_and_can_be_silenced(): void
    {
        config(['atutu.jobs.discovery.saved_search_limit' => 2]);

        $employer = User::factory()->create();
        $member = User::factory()->create();

        Sanctum::actingAs($member);

        $this->postJson('/api/v1/jobs/searches', [
            'q' => 'backend',
            'workplace' => JobPosting::WORKPLACE_REMOTE,
            'salary_min' => 900000,
        ])
            ->assertCreated()
            ->assertJsonPath('data.label', 'backend')
            ->assertJsonPath('data.notify', true)
            ->assertJsonPath('data.new_count', 0)
            ->json('data');

        $searchId = (int) $this->getJson('/api/v1/jobs/searches')->assertOk()->json('data.0.id');

        // The same filters update the stored search instead of forking it.
        $second = $this->postJson('/api/v1/jobs/searches', [
            'q' => 'backend',
            'workplace' => JobPosting::WORKPLACE_REMOTE,
            'salary_min' => 900000,
            'label' => 'Backend remote',
            'notify' => false,
        ])->assertCreated()->json('data');

        $this->assertSame($searchId, $second['id']);
        $this->assertSame('Backend remote', $second['label']);
        $this->assertFalse($second['notify']);
        $this->assertSame(1, JobSavedSearch::query()->count());

        $this->patchJson('/api/v1/jobs/searches/'.$searchId, ['notify' => true])
            ->assertOk()
            ->assertJsonPath('data.notify', true);

        $this->postJson('/api/v1/jobs/searches', ['q' => 'designer'])->assertCreated();

        $this->postJson('/api/v1/jobs/searches', ['q' => 'ops'])
            ->assertStatus(422)
            ->assertJsonPath('error.details.search.0', 'Remove a saved search first — you can keep 2.');

        $this->postJson('/api/v1/jobs/searches', ['seniority' => 'nonsense'])->assertStatus(422);

        // A job published after the search matches it.
        $this->travel(2)->minutes();

        $this->publish($employer, [
            'title' => 'Senior Backend Engineer',
            'company' => 'Wave Money',
            'workplace_type' => JobPosting::WORKPLACE_REMOTE,
            'salary_min' => 1000000,
            'salary_max' => 1500000,
        ]);

        Sanctum::actingAs($member);

        // Newest first: the untouched 'designer' search trails the matched one.
        $listed = collect($this->getJson('/api/v1/jobs/searches')->assertOk()->json('data'))->keyBy('id');

        $this->assertSame(1, $listed[$searchId]['new_count']);
        $this->assertSame(0, $listed[$listed->except([$searchId])->keys()->first()]['new_count']);

        $results = $this->getJson('/api/v1/jobs/searches/'.$searchId.'/results')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->json();

        $this->assertSame('Senior Backend Engineer', $results['data'][0]['title']);
        $this->assertSame(0, $results['meta']['search']['new_count']);

        // Reading the digest clears the badge for good.
        $this->travel(2)->minutes();

        $this->publish($employer, [
            'title' => 'Backend Platform Engineer',
            'company' => 'Wave Money',
            'workplace_type' => JobPosting::WORKPLACE_REMOTE,
            'salary_min' => 1000000,
            'salary_max' => 1500000,
        ]);

        Sanctum::actingAs($member);

        $this->getJson('/api/v1/jobs/searches')
            ->assertOk()
            ->assertJsonPath('data.1.new_count', 1);

        $this->postJson('/api/v1/jobs/searches/'.$searchId.'/seen')
            ->assertOk()
            ->assertJsonPath('data.new_count', 0);

        $this->getJson('/api/v1/jobs/searches')
            ->assertOk()
            ->assertJsonPath('data.1.new_count', 0);

        $stranger = User::factory()->create();
        Sanctum::actingAs($stranger);

        $this->getJson('/api/v1/jobs/searches/'.$searchId.'/results')->assertNotFound();
        $this->deleteJson('/api/v1/jobs/searches/'.$searchId)->assertNotFound();

        Sanctum::actingAs($member);
        $this->deleteJson('/api/v1/jobs/searches/'.$searchId)->assertOk();

        $this->assertSame(1, JobSavedSearch::query()->count());
    }

    public function test_the_maintenance_run_digests_saved_searches_once(): void
    {
        $employer = User::factory()->create();
        $member = User::factory()->create();

        Sanctum::actingAs($member);
        $this->postJson('/api/v1/jobs/searches', [
            'skill' => 'laravel',
            'category' => JobPosting::CATEGORY_TECHNOLOGY,
        ])->assertCreated();

        $other = User::factory()->create();
        Sanctum::actingAs($other);
        $this->postJson('/api/v1/jobs/searches', ['q' => 'nothing matches this'])->assertCreated();

        $this->publish($employer, [
            'title' => 'Laravel Engineer',
            'company' => 'Wave Money',
            'skills' => ['laravel'],
        ]);

        Artisan::call('jobs:maintain', ['--json' => true]);

        $summary = json_decode(trim(Artisan::output()), true);

        $this->assertTrue($summary['ok']);
        $this->assertSame(1, $summary['search_digests']);
        $this->assertSame(0, $summary['featured_cleared']);

        $notification = UserNotification::query()->where('type', 'job.search_match')->firstOrFail();

        $this->assertSame($member->id, $notification->user_id);
        $this->assertSame('1 new job match your search', $notification->title);
        $this->assertStringContainsString('Laravel Engineer', $notification->body);

        $target = NotificationTarget::for($notification);

        $this->assertSame('job', $target['screen']);
        $this->assertArrayHasKey('job_saved_search_id', $target['params']);

        // Nothing new since the digest, so the second run stays quiet.
        Artisan::call('jobs:maintain', ['--json' => true]);
        $this->assertSame(0, json_decode(trim(Artisan::output()), true)['search_digests']);

        Artisan::call('jobs:maintain', ['--json' => true, '--skip-searches' => true]);
        $this->assertSame(0, json_decode(trim(Artisan::output()), true)['search_digests']);

        $this->assertSame(1, UserNotification::query()->where('type', 'job.search_match')->count());
    }

    public function test_social_proof_names_the_connections_behind_a_job(): void
    {
        $employer = User::factory()->create();
        $viewer = User::factory()->create(['name' => 'Ko Ko']);
        $friend = User::factory()->create(['name' => 'Ma Ma']);
        $colleague = User::factory()->create(['name' => 'Aung Aung']);

        $jobId = $this->publish($employer, [
            'title' => 'Backend Engineer',
            'company' => 'City Mart Group',
            'workplace_type' => JobPosting::WORKPLACE_HYBRID,
        ]);

        $companyId = (int) JobPosting::query()->findOrFail($jobId)->job_company_id;

        Sanctum::actingAs($friend);

        $this->patchJson('/api/v1/jobs/profile', [
            'headline' => 'Payments engineer',
            'skills' => ['laravel'],
        ])->assertOk();

        $this->postJson('/api/v1/jobs/profile/experiences', [
            'title' => 'Senior Backend Engineer',
            'company' => 'City Mart Group',
            'starts_at' => '2022-01-01',
            'is_current' => true,
        ])->assertCreated();

        Sanctum::actingAs($colleague);

        $this->postJson('/api/v1/jobs/'.$jobId.'/apply', [])
            ->assertCreated();

        Sanctum::actingAs($viewer);

        // Before any connection is involved the counts stay at zero.
        $proof = $this->getJson('/api/v1/jobs/'.$jobId)
            ->assertOk()
            ->assertJsonPath('data.social_proof.work_here_count', 0)
            ->json('data.social_proof');

        $this->assertSame([], $proof['work_here']);
        $this->assertSame(0, $proof['applied_count']);
        // What does not need a connection is still useful: how hot the posting is.
        $this->assertSame(1, $proof['applied_last_day']);

        foreach ([$friend, $colleague] as $connection) {
            Contact::query()->create([
                'user_id' => $viewer->id,
                'name' => $connection->name,
                'phone' => '+95900'.str_pad((string) $connection->id, 7, '0', STR_PAD_LEFT),
                'matched_user_id' => $connection->id,
            ]);
        }

        $proof = $this->getJson('/api/v1/jobs/'.$jobId)
            ->assertOk()
            ->json('data.social_proof');

        $this->assertSame(1, $proof['work_here_count']);
        $this->assertSame($friend->id, $proof['work_here'][0]['id']);
        $this->assertSame('Senior Backend Engineer', $proof['work_here'][0]['title']);
        $this->assertSame(1, $proof['applied_count']);
        $this->assertSame(1, $proof['applied_last_day']);

        $this->getJson('/api/v1/jobs?proof=1')
            ->assertOk()
            ->assertJsonPath('data.0.social_proof.work_here_count', 1);

        $this->getJson('/api/v1/jobs/recommended')
            ->assertOk()
            ->assertJsonPath('data.0.social_proof.applied_count', 1);

        $this->getJson('/api/v1/jobs/companies/'.$companyId)
            ->assertOk()
            ->assertJsonPath('meta.proof.work_here_count', 1)
            ->assertJsonPath('meta.proof.work_here.0.name', 'Ma Ma');
    }
}
