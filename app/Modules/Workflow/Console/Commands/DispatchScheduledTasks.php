<?php

namespace App\Modules\Workflow\Console\Commands;

use App\Modules\Workflow\Models\ScheduledTask;
use Carbon\CarbonImmutable;
use Cron\CronExpression;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Throwable;

/**
 * Runs the workspace scheduled tasks that are due.
 *
 * One platform command walks the queue of due tasks hourly, so no app has to
 * register its own recurring jobs: a task names the artisan command to run and
 * the platform keeps the timestamps honest. A task that throws is recorded as
 * failed and stays active — its next slot is still scheduled, because a nightly
 * report that breaks once must not vanish.
 */
class DispatchScheduledTasks extends Command
{
    protected $signature = 'workflow:dispatch-scheduled-tasks {--dry-run : List due tasks without running them}';

    protected $description = 'Run the workspace scheduled tasks that are due';

    public function handle(): int
    {
        $due = ScheduledTask::query()->due()->orderBy('next_run_at')->limit(50)->get();

        if ($due->isEmpty()) {
            $this->info('No scheduled tasks are due.');

            return self::SUCCESS;
        }

        foreach ($due as $task) {
            if ($this->option('dry-run')) {
                $this->line(sprintf('[%d] %s (workspace %d) -> %s', $task->id, $task->name, $task->workspace_id, (string) $task->command));

                continue;
            }

            $this->runTask($task);
        }

        return self::SUCCESS;
    }

    private function runTask(ScheduledTask $task): void
    {
        $command = trim((string) $task->command);

        // Slot the next run from now, not from the missed slot: a host that was off
        // for a week would otherwise leave next_run_at in the past and the task would
        // fire on every tick until it caught up.
        $task->forceFill([
            'last_run_at' => now(),
            'next_run_at' => $this->nextRunAt($task),
        ])->save();

        if ($command === '') {
            $task->forceFill(['last_status' => 'skipped'])->save();

            return;
        }

        try {
            Artisan::call($command);
            $task->forceFill(['last_status' => 'success'])->save();
        } catch (Throwable $exception) {
            $task->forceFill(['last_status' => 'failed'])->save();

            report($exception);
        }
    }

    /**
     * The next slot for a task, honouring its cron expression when one is set.
     *
     * The schema has always accepted a cron_expression but the dispatcher treated
     * `cron` as "daily"; that made a stored "0 * * * *" quietly wrong. A malformed
     * expression falls back to the interval so a bad row cannot stop the task.
     */
    private function nextRunAt(ScheduledTask $task): CarbonImmutable
    {
        $now = CarbonImmutable::now($task->timezone ?: null);

        if ($task->frequency === ScheduledTask::FREQUENCY_CRON) {
            $expression = trim((string) $task->cron_expression);

            if ($expression !== '') {
                try {
                    return CarbonImmutable::instance(
                        CronExpression::factory($expression)->getNextRunDate($now),
                    );
                } catch (Throwable) {
                    // fall through to the interval
                }
            }
        }

        return $now->add($this->interval($task));
    }

    private function interval(ScheduledTask $task): \DateInterval
    {
        return match ($task->frequency) {
            ScheduledTask::FREQUENCY_HOURLY => new \DateInterval('PT1H'),
            ScheduledTask::FREQUENCY_WEEKLY => new \DateInterval('P7D'),
            ScheduledTask::FREQUENCY_MONTHLY => new \DateInterval('P1M'),
            default => new \DateInterval('P1D'),
        };
    }
}
