<?php

namespace Tests\Feature;

use App\Modules\Jobs\Models\JobPosting;
use App\Modules\Jobs\Models\JobTeam;
use App\Modules\Jobs\Models\JobTeamMember;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class JobTeamTest extends TestCase
{
    use RefreshDatabase;

    private function assertFieldError(TestResponse $response, string $field): void
    {
        $response->assertUnprocessable();

        $details = (array) $response->json('error.details');
        $fields = isset($details['fields']) && is_array($details['fields']) ? $details['fields'] : $details;

        $this->assertArrayHasKey($field, $fields);
    }

    private function team(User $owner, array $attributes = []): JobTeam
    {
        Sanctum::actingAs($owner);

        $id = $this->postJson('/api/v1/job-teams', array_merge([
            'name' => 'Downtown Crew',
            'profession' => 'Electrician',
            'description' => 'Two vans, five hands.',
        ], $attributes))->assertCreated()->json('data.id');

        return JobTeam::query()->findOrFail($id);
    }

    private function join(User $user, string $code): void
    {
        Sanctum::actingAs($user);
        $this->postJson('/api/v1/job-teams/join', ['invite_code' => $code])->assertOk();
    }

    public function test_creating_a_team_makes_the_owner_the_first_active_member(): void
    {
        $owner = User::factory()->create();

        Sanctum::actingAs($owner);
        $response = $this->postJson('/api/v1/job-teams', [
            'name' => 'Downtown Crew',
            'profession' => 'Electrician',
            'description' => 'Two vans, five hands.',
        ])->assertCreated();

        $response
            ->assertJsonPath('data.name', 'Downtown Crew')
            ->assertJsonPath('data.is_owner', true)
            ->assertJsonPath('data.is_member', true)
            ->assertJsonPath('data.members_count', 1)
            ->assertJsonPath('data.members.0.role', JobTeam::ROLE_OWNER);

        $team = JobTeam::query()->firstOrFail();

        $this->assertSame(8, strlen($team->invite_code));
        $this->assertSame(26, strlen($team->uuid));
        $this->assertDatabaseHas('job_team_members', [
            'team_id' => $team->id,
            'user_id' => $owner->id,
            'role' => JobTeam::ROLE_OWNER,
            'status' => JobTeam::STATUS_ACTIVE,
        ]);
    }

    public function test_members_join_with_the_invite_code_and_leave(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $team = $this->team($owner);

        $this->join($member, strtolower($team->invite_code));

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $owner->id,
            'type' => 'job.team_member_joined',
        ]);

        Sanctum::actingAs($member);
        $this->getJson('/api/v1/job-teams/mine')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->postJson('/api/v1/job-teams/'.$team->id.'/leave')
            ->assertOk()
            ->assertJsonPath('data.is_member', false);

        $this->assertDatabaseHas('job_team_members', [
            'team_id' => $team->id,
            'user_id' => $member->id,
            'status' => JobTeam::STATUS_LEFT,
        ]);
    }

    public function test_duplicate_join_and_owner_leave_are_rejected(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $team = $this->team($owner);

        $this->join($member, $team->invite_code);

        Sanctum::actingAs($member);
        $this->assertFieldError(
            $this->postJson('/api/v1/job-teams/join', ['invite_code' => $team->invite_code]),
            'invite_code',
        );

        Sanctum::actingAs($owner);
        $this->assertFieldError(
            $this->postJson('/api/v1/job-teams/'.$team->id.'/leave'),
            'team',
        );
    }

    public function test_only_the_owner_can_update_or_remove_members(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $outsider = User::factory()->create();
        $team = $this->team($owner);
        $this->join($member, $team->invite_code);

        Sanctum::actingAs($member);
        $this->patchJson('/api/v1/job-teams/'.$team->id, ['name' => 'Renamed'])->assertForbidden();
        $this->deleteJson('/api/v1/job-teams/'.$team->id.'/members/'.$owner->id)->assertForbidden();

        Sanctum::actingAs($outsider);
        $this->deleteJson('/api/v1/job-teams/'.$team->id.'/members/'.$member->id)->assertForbidden();

        Sanctum::actingAs($owner);
        $this->patchJson('/api/v1/job-teams/'.$team->id, ['name' => 'Renamed'])->assertOk();

        $this->deleteJson('/api/v1/job-teams/'.$team->id.'/members/'.$member->id)->assertOk();

        $this->assertDatabaseHas('job_team_members', [
            'team_id' => $team->id,
            'user_id' => $member->id,
            'status' => JobTeam::STATUS_LEFT,
        ]);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $member->id,
            'type' => 'job.team_member_removed',
        ]);
    }

    public function test_team_list_filters_and_marks_membership(): void
    {
        $owner = User::factory()->create();
        $viewer = User::factory()->create();
        $team = $this->team($owner, ['name' => 'Harbour Welders', 'profession' => 'Welder']);
        $this->team($owner, ['name' => 'Garden Squad', 'profession' => 'Gardener']);

        $this->join($viewer, $team->invite_code);

        Sanctum::actingAs($viewer);
        $this->getJson('/api/v1/job-teams?profession=weld')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $team->id)
            ->assertJsonPath('data.0.is_member', true);

        $this->getJson('/api/v1/job-teams?profession=garden')
            ->assertOk()
            ->assertJsonPath('data.0.is_member', false);
    }

    public function test_team_feed_is_members_only_and_lists_shared_jobs(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $outsider = User::factory()->create();
        $employer = User::factory()->create();
        $team = $this->team($owner);
        $this->join($member, $team->invite_code);

        $job = JobPosting::query()->create([
            'user_id' => $employer->id,
            'title' => 'Night Shift Welder',
            'slug' => 'night-shift-welder-'.uniqid(),
            'company' => 'Harbour Works',
            'category' => JobPosting::CATEGORY_CONSTRUCTION,
            'employment_type' => JobPosting::TYPE_TEMPORARY,
            'description' => 'Six weeks of night work.',
            'currency' => 'ATT',
            'is_active' => true,
        ]);

        Sanctum::actingAs($member);
        $this->postJson('/api/v1/jobs/'.$job->id.'/share', ['team_id' => $team->id])
            ->assertCreated()
            ->assertJsonPath('data.team.id', $team->id);

        $this->getJson('/api/v1/job-teams/'.$team->id.'/shares')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.job.title', 'Night Shift Welder');

        Sanctum::actingAs($outsider);
        $this->getJson('/api/v1/job-teams/'.$team->id.'/shares')->assertForbidden();

        Sanctum::actingAs($member);
        $this->getJson('/api/v1/job-teams/'.$team->id)
            ->assertOk()
            ->assertJsonPath('data.invite_code', $team->invite_code)
            ->assertJsonCount(1, 'data.shares');

        Sanctum::actingAs($outsider);
        $this->getJson('/api/v1/job-teams/'.$team->id)
            ->assertOk()
            ->assertJsonMissingPath('data.invite_code');
    }

    public function test_public_lookup_resolves_both_the_slug_and_a_numeric_id(): void
    {
        $owner = User::factory()->create();
        $team = $this->team($owner);

        $this->getJson('/api/v1/job-teams/slug/'.$team->slug)
            ->assertOk()
            ->assertJsonPath('data.id', $team->id);

        $this->getJson('/api/v1/job-teams/slug/'.$team->id)
            ->assertOk()
            ->assertJsonPath('data.id', $team->id);

        $this->getJson('/api/v1/job-teams/slug/no-such-crew')->assertNotFound();
    }

    public function test_inactive_teams_reject_new_members_and_hide_from_discovery(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $team = $this->team($owner);

        Sanctum::actingAs($owner);
        $this->patchJson('/api/v1/job-teams/'.$team->id, ['is_active' => false])->assertOk();

        Sanctum::actingAs($member);
        $this->assertFieldError(
            $this->postJson('/api/v1/job-teams/join', ['invite_code' => $team->invite_code]),
            'invite_code',
        );

        $this->getJson('/api/v1/job-teams')->assertOk()->assertJsonCount(0, 'data');

        $this->assertSame(0, JobTeamMember::query()->where('user_id', $member->id)->count());
    }
}
