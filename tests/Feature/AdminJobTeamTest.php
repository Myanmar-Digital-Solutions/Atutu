<?php

namespace Tests\Feature;

use App\Modules\Jobs\Models\JobTeam;
use App\Modules\Jobs\Models\JobTeamReview;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminJobTeamTest extends TestCase
{
    use RefreshDatabase;

    private function crew(User $owner, array $attributes = []): JobTeam
    {
        Sanctum::actingAs($owner);

        $id = $this->postJson('/api/v1/job-teams', array_merge([
            'name' => 'Admin Crew',
            'profession' => 'electrician',
            'city' => 'Yangon',
            'visibility' => 'public',
        ], $attributes))->assertCreated()->json('data.id');

        return JobTeam::query()->findOrFail($id);
    }

    public function test_admin_can_verify_suspend_and_reactivate_a_crew(): void
    {
        $admin = User::factory()->admin()->create();
        $owner = User::factory()->create();
        $team = $this->crew($owner);

        $this->actingAs($admin)
            ->post(route('admin.jobs.teams.verify', $team))
            ->assertRedirect();
        $team->refresh();
        $this->assertTrue($team->is_verified);
        $this->assertNotNull($team->verified_at);

        $this->actingAs($admin)
            ->post(route('admin.jobs.teams.suspend', $team), ['reason' => 'Repeated no-shows'])
            ->assertRedirect();
        $team->refresh();
        $this->assertNotNull($team->suspended_at);
        $this->assertSame('Repeated no-shows', $team->suspension_reason);

        // Suspended crews disappear from public discovery and public profiles.
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/v1/job-teams/slug/'.$team->slug)->assertNotFound();
        $this->getJson('/api/v1/job-teams')->assertOk()->assertJsonCount(0, 'data');

        $this->actingAs($admin)
            ->post(route('admin.jobs.teams.reactivate', $team))
            ->assertRedirect();
        $team->refresh();
        $this->assertNull($team->suspended_at);
        $this->assertNull($team->suspension_reason);
    }

    public function test_admin_can_unverify_a_crew(): void
    {
        $admin = User::factory()->admin()->create();
        $team = $this->crew(User::factory()->create());
        $team->forceFill(['is_verified' => true, 'verified_at' => now()])->save();

        $this->actingAs($admin)
            ->post(route('admin.jobs.teams.verify', $team), ['verified' => 0])
            ->assertRedirect();

        $team->refresh();
        $this->assertFalse($team->is_verified);
        $this->assertNull($team->verified_at);
    }

    public function test_admin_can_hide_and_republish_a_crew_review_but_not_across_crews(): void
    {
        $admin = User::factory()->admin()->create();
        $author = User::factory()->create();
        $team = $this->crew(User::factory()->create());
        $other = $this->crew(User::factory()->create());

        $review = JobTeamReview::query()->create([
            'team_id' => $team->id,
            'author_id' => $author->id,
            'rating' => 4,
            'comment' => 'Solid work.',
            'status' => JobTeamReview::STATUS_PUBLISHED,
        ]);

        $this->actingAs($admin)
            ->post(route('admin.jobs.teams.reviews.status', [$team, $review]), [
                'status' => JobTeamReview::STATUS_HIDDEN,
            ])
            ->assertRedirect();
        $this->assertSame(JobTeamReview::STATUS_HIDDEN, $review->refresh()->status);

        $this->actingAs($admin)
            ->post(route('admin.jobs.teams.reviews.status', [$other, $review]), [
                'status' => JobTeamReview::STATUS_PUBLISHED,
            ])
            ->assertNotFound();

        $this->actingAs($admin)
            ->post(route('admin.jobs.teams.reviews.status', [$team, $review]), [
                'status' => JobTeamReview::STATUS_PUBLISHED,
            ])
            ->assertRedirect();
        $this->assertSame(JobTeamReview::STATUS_PUBLISHED, $review->refresh()->status);
    }

    public function test_crew_console_filters_and_exports(): void
    {
        $admin = User::factory()->admin()->create();
        $team = $this->crew(User::factory()->create(), ['name' => 'Exportable Crew']);
        $team->forceFill(['is_verified' => true, 'verified_at' => now()])->save();

        $this->actingAs($admin)
            ->get(route('admin.jobs.teams.index', ['state' => 'verified', 'sort' => 'name']))
            ->assertOk()
            ->assertSee('Exportable Crew');

        $this->actingAs($admin)
            ->get(route('admin.jobs.teams.export', ['q' => 'Exportable']))
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');
    }
}
