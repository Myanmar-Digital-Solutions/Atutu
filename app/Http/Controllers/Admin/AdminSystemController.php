<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Integrations\Http\Controllers\HealthController;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Workflow\Models\ScheduledTask;
use Cron\CronExpression;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;
use Throwable;

class AdminSystemController extends Controller
{
    use InteractsWithAdminPanel;

    public function health(Request $request): View
    {
        $payload = app(HealthController::class)()->getData(true);

        $checks = $payload['checks'] ?? [];
        $services = $payload['services'] ?? [];
        $details = $payload['details'] ?? [];

        $failing = array_keys(array_filter($checks, fn ($passed) => $passed === false));

        $failedJobs = [];
        $failedTable = (string) config('queue.failed.table', 'failed_jobs');

        if (Schema::hasTable($failedTable)) {
            $failedJobs = DB::table($failedTable)
                ->select(['id', 'connection', 'queue', 'payload', 'exception', 'failed_at'])
                ->orderByDesc('id')
                ->limit(10)
                ->get()
                ->map(fn ($job) => [
                    'id' => $job->id,
                    'queue' => $job->queue,
                    'exception' => mb_substr((string) strtok((string) $job->exception, "\n"), 0, 160),
                    'failed_at' => $job->failed_at
                        ? Carbon::parse($job->failed_at)->diffForHumans()
                        : null,
                ])
                ->all();
        }

        return view('admin.system.health', [
            'healthy' => ! in_array(false, $checks, true),
            'checks' => $checks,
            'services' => $services,
            'details' => $details,
            'failing' => $failing,
            'failedJobs' => $failedJobs,
            'automation' => $this->scheduledAutomation(),
            'workspaceTasks' => $this->workspaceAutomation(),
            'checkedAt' => $payload['time'] ?? now()->toIso8601String(),
            'environment' => $payload['environment'] ?? app()->environment(),
        ]);
    }

    /**
     * Every command the platform schedule knows about, with the next time it will
     * fire. The health page already reported the scheduler heartbeat; without the
     * commands behind it an operator could not tell what the heartbeat was running.
     *
     * @return list<array{command: string, expression: string, next_run: string|null, next_run_human: string|null}>
     */
    private function scheduledAutomation(): array
    {
        $rows = [];

        foreach (app(Schedule::class)->events() as $event) {
            $next = null;

            try {
                $next = Carbon::instance(
                    CronExpression::factory((string) $event->expression)->getNextRunDate(now()),
                );
            } catch (Throwable) {
                // An unparsable row still gets listed; the next run is simply unknown.
            }

            $rows[] = [
                'command' => $this->scheduleLabel((string) $event->command, $event->description),
                'expression' => (string) $event->expression,
                'next_run' => $next?->toIso8601String(),
                'next_run_human' => $next?->diffForHumans(),
            ];
        }

        usort($rows, fn (array $a, array $b): int => strcmp((string) $a['next_run'], (string) $b['next_run']));

        return $rows;
    }

    /**
     * The platform schedule above only lists the ticker; these are the rows
     * `workflow:dispatch-scheduled-tasks` actually acts on. Without them an
     * operator sees that the dispatcher runs but not which workspace task last
     * failed or when the next one is due.
     *
     * @return list<array<string, mixed>>
     */
    private function workspaceAutomation(): array
    {
        $model = new ScheduledTask;
        $connection = $model->getConnectionName();

        if (! Schema::connection($connection)->hasTable($model->getTable())) {
            return [];
        }

        return ScheduledTask::query()
            ->with('workspace:id,name')
            ->orderBy('next_run_at')
            ->orderBy('id')
            ->limit(50)
            ->get()
            ->map(fn (ScheduledTask $task): array => [
                'id' => (int) $task->id,
                'name' => (string) $task->name,
                'app' => (string) $task->app,
                'workspace' => $task->workspace?->name,
                'schedule' => $task->frequency === ScheduledTask::FREQUENCY_CRON
                    ? (string) ($task->cron_expression ?: 'cron')
                    : ucfirst((string) $task->frequency),
                'next_run_human' => $task->next_run_at?->diffForHumans(),
                'last_run_human' => $task->last_run_at?->diffForHumans(),
                'last_status' => (string) ($task->last_status ?: 'never'),
                'is_active' => (bool) $task->is_active,
            ])
            ->all();
    }

    /**
     * Events built with Schedule::command() carry the whole PHP invocation; only the
     * artisan command is useful here, and the server path should not be on a shared page.
     */
    private function scheduleLabel(string $command, ?string $description): string
    {
        if ($description !== null && trim($description) !== '') {
            return trim($description);
        }

        if (preg_match('/artisan"?\s+(.+)$/', $command, $matches) === 1) {
            return trim($matches[1]);
        }

        return $command !== '' ? $command : 'Closure';
    }
}
