<?php

namespace Tests\Feature;

use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Workflow\Models\ScheduledTask;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WorkflowScheduledTaskTest extends TestCase
{
    use RefreshDatabase;

    private function workspace(): SuiteWorkspace
    {
        return SuiteWorkspace::query()->create([
            'name' => 'Automation Co',
            'slug' => 'automation-co',
            'status' => 'active',
            'owner_id' => null,
        ]);
    }

    private function task(array $attributes): ScheduledTask
    {
        return ScheduledTask::query()->create(array_merge([
            'workspace_id' => $this->workspace()->id,
            'name' => 'Automation',
            'frequency' => ScheduledTask::FREQUENCY_DAILY,
            'command' => 'list',
            'is_active' => true,
        ], $attributes));
    }

    public function test_a_cron_task_lands_on_its_cron_slot_not_a_daily_one(): void
    {
        $task = $this->task([
            'frequency' => ScheduledTask::FREQUENCY_CRON,
            'cron_expression' => '*/15 * * * *',
            'next_run_at' => now()->subMinutes(2),
        ]);

        $this->artisan('workflow:dispatch-scheduled-tasks')->assertSuccessful();

        $fresh = $task->fresh();
        $this->assertSame('success', $fresh->last_status);
        $this->assertTrue($fresh->next_run_at->isFuture());
        $this->assertSame(0, (int) $fresh->next_run_at->minute % 15);
        $this->assertTrue($fresh->next_run_at->lessThanOrEqualTo(now()->addMinutes(15)));
    }

    public function test_a_missed_slot_does_not_replay_every_minute(): void
    {
        $task = $this->task(['next_run_at' => now()->subDays(3)]);

        $this->artisan('workflow:dispatch-scheduled-tasks')->assertSuccessful();

        $next = $task->fresh()->next_run_at;
        $this->assertTrue($next->isFuture());
        $this->assertTrue($next->greaterThan(now()->addHours(23)));
    }

    public function test_an_unparsable_cron_expression_falls_back_to_the_interval(): void
    {
        $task = $this->task([
            'frequency' => ScheduledTask::FREQUENCY_CRON,
            'cron_expression' => 'not a cron',
            'next_run_at' => now()->subMinute(),
        ]);

        $this->artisan('workflow:dispatch-scheduled-tasks')->assertSuccessful();

        $next = $task->fresh()->next_run_at;
        $this->assertTrue($next->isFuture());
        $this->assertTrue($next->greaterThan(now()->addHours(23)));
    }
}
