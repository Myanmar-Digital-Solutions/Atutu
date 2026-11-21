<?php

namespace Tests\Feature;

use App\Modules\Chat\Models\Conversation;
use App\Modules\Moments\Models\Moment;
use App\Modules\Reports\Models\Report;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ReportTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function admin(array $attributes = []): User
    {
        return User::factory()->admin()->create($attributes);
    }

    private function moment(User $author, array $attributes = []): Moment
    {
        return Moment::query()->create(array_merge([
            'user_id' => $author->id,
            'body' => 'Reported moment',
            'visibility' => Moment::VISIBILITY_PUBLIC,
        ], $attributes));
    }

    public function test_users_can_report_others_and_duplicates_or_self_reports_are_blocked(): void
    {
        $admin = $this->admin();
        $reporter = User::factory()->create();
        $target = User::factory()->create();

        Sanctum::actingAs($reporter);

        $payload = [
            'target_type' => 'user',
            'target_id' => $target->id,
            'category' => 'harassment',
            'description' => 'Repeated abusive messages',
        ];

        $this->postJson('/api/reports', $payload)
            ->assertCreated()
            ->assertJsonPath('status', Report::STATUS_OPEN)
            ->assertJsonPath('target_type', 'User')
            ->assertJsonPath('target_id', $target->id)
            ->assertJsonPath('category', 'harassment');

        $this->assertDatabaseHas('reports', [
            'reporter_id' => $reporter->id,
            'reportable_type' => User::class,
            'reportable_id' => $target->id,
            'category' => 'harassment',
            'status' => Report::STATUS_OPEN,
        ]);

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $admin->id,
            'type' => 'report.created',
        ]);

        $this->postJson('/api/reports', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('target_id');

        $this->postJson('/api/reports', [
            'target_type' => 'user',
            'target_id' => $reporter->id,
            'category' => 'other',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('target_id');

        $this->postJson('/api/reports', [
            'target_type' => 'user',
            'target_id' => 999999,
            'category' => 'other',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('target_id');

        $this->getJson('/api/reports')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.category', 'harassment');
    }

    public function test_reports_require_access_to_the_reported_content(): void
    {
        $viewer = User::factory()->create();
        $author = User::factory()->create();

        $private = $this->moment($author, ['visibility' => Moment::VISIBILITY_PRIVATE]);

        $conversation = Conversation::query()->create([
            'type' => 'direct',
            'direct_key' => Conversation::directKeyFor($author->id, $viewer->id),
            'created_by' => $author->id,
        ]);
        $conversation->participants()->attach($author->id);

        Sanctum::actingAs($viewer);

        $this->postJson('/api/reports', [
            'target_type' => 'moment',
            'target_id' => $private->id,
            'category' => 'inappropriate_content',
        ])->assertNotFound();

        $this->postJson('/api/reports', [
            'target_type' => 'conversation',
            'target_id' => $conversation->id,
            'category' => 'abuse',
        ])->assertNotFound();
    }

    public function test_admin_resolution_removes_reported_content_and_notifies_the_reporter(): void
    {
        $admin = $this->admin();
        $reporter = User::factory()->create();
        $author = User::factory()->create();

        $moment = $this->moment($author);

        $report = Report::query()->create([
            'reporter_id' => $reporter->id,
            'reportable_type' => Moment::class,
            'reportable_id' => $moment->id,
            'category' => 'inappropriate_content',
            'description' => 'Not safe for work',
            'status' => Report::STATUS_OPEN,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.reports.index', ['status' => 'all']))
            ->assertOk()
            ->assertSee('inappropriate_content');

        $this->actingAs($admin)
            ->get(route('admin.reports.show', $report))
            ->assertOk()
            ->assertSee('Not safe for work');

        $this->actingAs($admin)
            ->post(route('admin.reports.resolve', $report), [
                'status' => Report::STATUS_RESOLVED,
                'action' => 'delete_moment',
                'resolution_note' => 'Removed for nudity.',
            ])
            ->assertRedirect(route('admin.reports.show', $report))
            ->assertSessionHas('status');

        $report->refresh();

        $this->assertSame(Report::STATUS_RESOLVED, $report->status);
        $this->assertSame($admin->id, $report->reviewed_by);
        $this->assertSame('Removed for nudity.', $report->resolution_note);
        $this->assertNotNull($report->reviewed_at);

        $this->assertSoftDeleted('moments', ['id' => $moment->id]);

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $reporter->id,
            'type' => 'report.reviewed',
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'admin.report_reviewed',
            'subject_id' => $report->id,
        ]);

        $this->actingAs($admin)
            ->post(route('admin.reports.resolve', $report), [
                'status' => Report::STATUS_DISMISSED,
            ])
            ->assertRedirect()
            ->assertSessionHas('status');

        $this->assertSame(Report::STATUS_RESOLVED, $report->fresh()->status);
    }

    public function test_ban_user_action_bans_the_reported_account_and_revokes_tokens(): void
    {
        $admin = $this->admin();
        $reporter = User::factory()->create();
        $target = User::factory()->create();
        $target->createToken('mobile');

        $report = Report::query()->create([
            'reporter_id' => $reporter->id,
            'reportable_type' => User::class,
            'reportable_id' => $target->id,
            'category' => 'scam',
            'status' => Report::STATUS_OPEN,
        ]);

        $this->actingAs($admin)
            ->post(route('admin.reports.resolve', $report), [
                'status' => Report::STATUS_RESOLVED,
                'action' => 'ban_user',
            ])
            ->assertRedirect(route('admin.reports.show', $report));

        $this->assertNotNull($target->fresh()->banned_at);
        $this->assertSame(0, $target->tokens()->count());
        $this->assertSame(Report::STATUS_RESOLVED, $report->fresh()->status);
    }
}
