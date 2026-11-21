<?php

namespace App\Modules\Workflow\Services;

use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Services\AutomationService;
use App\Modules\Suite\Support\FilterGrammar;
use App\Modules\Suite\Support\SuiteSubjects;
use App\Modules\Workflow\Models\Workflow;
use App\Modules\Workflow\Models\WorkflowRun;
use App\Modules\Workflow\Models\WorkflowRunLog;
use App\Modules\Workflow\Models\WorkflowStep;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * Runs an active workflow against one subject row, after the app has saved it.
 *
 * Conditions reuse the suite's filter grammar and facts, and every action step is
 * executed by the automation executor, so a workflow can never do something a flat
 * rule cannot — the guarded vocabulary is one surface. Runs are idempotent per
 * (workflow, subject, trigger) via an optional fingerprint: an `once` trigger fires
 * a workflow once per record, matching `suite_automations.once_per_record`.
 */
class WorkflowRunner
{
    public function __construct(
        private readonly AutomationService $automations,
        private readonly ApprovalService $approvals,
    ) {}

    /**
     * @return array{status: string, steps: int}
     */
    public function run(
        SuiteWorkspace $workspace,
        Workflow $workflow,
        string $token,
        int $subjectId,
        string $trigger,
        ?SuiteMember $actor = null,
    ): array {
        if ($workflow->workspace_id !== $workspace->id || ! $workflow->is_active) {
            return ['status' => WorkflowRun::STATUS_SKIPPED, 'steps' => 0];
        }

        $subject = SuiteSubjects::find($workspace, $token, $subjectId);

        if ($subject === null) {
            return ['status' => WorkflowRun::STATUS_SKIPPED, 'steps' => 0];
        }

        $fingerprint = $this->fingerprint($workflow, $token, $subjectId, $trigger);

        if ($fingerprint !== null && WorkflowRun::query()
            ->where('workflow_id', $workflow->id)
            ->where('fingerprint', $fingerprint)
            ->where('status', WorkflowRun::STATUS_SUCCESS)
            ->exists()
        ) {
            return ['status' => WorkflowRun::STATUS_SKIPPED, 'steps' => 0];
        }

        $run = WorkflowRun::query()->create([
            'workflow_id' => $workflow->id,
            'subject_type' => $token,
            'subject_id' => $subjectId,
            'fingerprint' => $fingerprint,
            'status' => WorkflowRun::STATUS_RUNNING,
            'started_at' => now(),
            'workspace_id' => $workspace->id,
        ]);

        $executed = 0;

        try {
            $facts = SuiteSubjects::facts($subject, $workspace, $token);
            $steps = WorkflowStep::query()
                ->where('workflow_id', $workflow->id)
                ->where('is_active', true)
                ->orderBy('position')
                ->orderBy('id')
                ->get();

            foreach ($steps as $step) {
                $outcome = $this->step($workspace, $workflow, $run, $step, $token, $subject, $facts, $trigger, $actor);

                if ($outcome === 'halt') {
                    break;
                }

                if ($outcome === 'matched' || $outcome === 'acted') {
                    $executed++;
                }
            }

            $run->forceFill([
                'status' => WorkflowRun::STATUS_SUCCESS,
                'finished_at' => now(),
            ])->save();
        } catch (Throwable $exception) {
            $run->forceFill([
                'status' => WorkflowRun::STATUS_FAILED,
                'finished_at' => now(),
                'error' => mb_substr($exception->getMessage(), 0, 500),
            ])->save();

            report($exception);
        }

        WorkflowRunLog::query()->create([
            'run_id' => $run->id,
            'step_id' => null,
            'step_type' => null,
            'outcome' => $run->status,
            'detail' => $executed.' step(s) executed',
        ]);

        return ['status' => $run->status, 'steps' => $executed];
    }

    /**
     * @return string acted|matched|halt
     */
    private function step(
        SuiteWorkspace $workspace,
        Workflow $workflow,
        WorkflowRun $run,
        WorkflowStep $step,
        string $token,
        Model $subject,
        array $facts,
        string $trigger,
        ?SuiteMember $actor,
    ): string {
        $config = (array) $step->config;

        try {
            $outcome = match ($step->step_type) {
                WorkflowStep::TYPE_TRIGGER => $this->trigger($config, $trigger, $run, $step),
                WorkflowStep::TYPE_CONDITION => $this->condition($workspace, $token, $config, $facts, $run, $step),
                WorkflowStep::TYPE_ACTION => $this->action($workspace, $workflow, $token, $subject, $config, $run, $step, $actor),
                default => throw new \InvalidArgumentException('Unknown workflow step type.'),
            };
        } catch (Throwable $exception) {
            WorkflowRunLog::query()->create([
                'run_id' => $run->id,
                'step_id' => $step->id,
                'step_type' => $step->step_type,
                'outcome' => 'failed',
                'detail' => mb_substr($exception->getMessage(), 0, 500),
            ]);

            throw $exception;
        }

        return $outcome;
    }

    private function trigger(array $config, string $trigger, WorkflowRun $run, WorkflowStep $step): string
    {
        $listened = (array) ($config['on'] ?? ['saved']);

        $matches = in_array($trigger, $listened, true) || in_array('saved', $listened, true);

        WorkflowRunLog::query()->create([
            'run_id' => $run->id,
            'step_id' => $step->id,
            'step_type' => WorkflowStep::TYPE_TRIGGER,
            'outcome' => $matches ? 'matched' : 'skipped',
            'detail' => 'trigger '.implode('|', $listened).' vs '.$trigger,
        ]);

        return $matches ? 'matched' : 'halt';
    }

    private function condition(SuiteWorkspace $workspace, string $token, array $config, array $facts, WorkflowRun $run, WorkflowStep $step): string
    {
        $compiled = FilterGrammar::compile($workspace, $token, (array) ($config['filters'] ?? []), 10);
        $matches = FilterGrammar::matches($facts, FilterGrammar::read($workspace, $token, $compiled));

        WorkflowRunLog::query()->create([
            'run_id' => $run->id,
            'step_id' => $step->id,
            'step_type' => WorkflowStep::TYPE_CONDITION,
            'outcome' => $matches ? 'matched' : 'skipped',
        ]);

        return $matches ? 'matched' : 'halt';
    }

    private function action(
        SuiteWorkspace $workspace,
        Workflow $workflow,
        string $token,
        Model $subject,
        array $config,
        WorkflowRun $run,
        WorkflowStep $step,
        ?SuiteMember $actor,
    ): string {
        if (($config['type'] ?? '') === 'approval') {
            $this->approvals->request(
                $workspace,
                $workflow->app,
                $token,
                (int) $subject->id,
                (string) ($config['title'] ?? 'Approval requested by workflow '.$workflow->name),
                (array) ($config['steps'] ?? [['min_role' => 'admin']]),
                $actor,
            );

            WorkflowRunLog::query()->create([
                'run_id' => $run->id,
                'step_id' => $step->id,
                'step_type' => WorkflowStep::TYPE_ACTION,
                'outcome' => 'acted',
                'detail' => 'approval requested',
            ]);

            return 'acted';
        }

        $detail = $this->automations->executeAction($workspace, $token, $subject, $config, $actor);

        WorkflowRunLog::query()->create([
            'run_id' => $run->id,
            'step_id' => $step->id,
            'step_type' => WorkflowStep::TYPE_ACTION,
            'outcome' => 'acted',
            'detail' => mb_substr((string) $detail, 0, 500),
        ]);

        return 'acted';
    }

    private function fingerprint(Workflow $workflow, string $token, int $subjectId, string $trigger): ?string
    {
        if (! $this->firesOnce($workflow)) {
            return null;
        }

        return hash('sha256', implode('|', [$workflow->id, $token, $subjectId]));
    }

    /**
     * A workflow fires once per record when any active trigger step is marked
     * `once`, mirroring a flat rule's once_per_record.
     */
    private function firesOnce(Workflow $workflow): bool
    {
        return WorkflowStep::query()
            ->where('workflow_id', $workflow->id)
            ->where('step_type', WorkflowStep::TYPE_TRIGGER)
            ->where('is_active', true)
            ->get()
            ->contains(fn (WorkflowStep $step) => (bool) (($step->config['once'] ?? false) === true));
    }
}
