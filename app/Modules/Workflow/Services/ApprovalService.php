<?php

namespace App\Modules\Workflow\Services;

use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use App\Modules\Suite\Support\SuiteApps;
use App\Modules\Workflow\Models\Approval;
use App\Modules\Workflow\Models\ApprovalAction;
use App\Modules\Workflow\Models\ApprovalStep;
use Illuminate\Validation\ValidationException;

/**
 * Multi-step approvals over any suite subject.
 *
 * A chain is a list of steps; step one must clear before step two opens. A step
 * names either a specific member or a role floor inside the subject's app. The
 * requester may never approve their own request — the person asking and the person
 * agreeing must not be the same row.
 */
class ApprovalService
{
    /**
     * @param  list<array{approver_member_id?: int, min_role?: string}>  $stepDefinitions
     */
    public function request(
        SuiteWorkspace $workspace,
        string $app,
        string $subjectType,
        int $subjectId,
        string $title,
        array $stepDefinitions,
        ?SuiteMember $requester = null,
    ): Approval {
        SuiteApps::app($app);

        if ($stepDefinitions === []) {
            throw ValidationException::withMessages(['steps' => ['An approval needs at least one step.']]);
        }

        return BusinessSchema::transaction(function () use ($workspace, $app, $subjectType, $subjectId, $title, $stepDefinitions, $requester): Approval {
            $approval = Approval::query()->create([
                'app' => $app,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'title' => $title,
                'requested_by_member_id' => $requester?->id,
                'status' => Approval::STATUS_PENDING,
                'requested_at' => now(),
                'workspace_id' => $workspace->id,
            ]);

            foreach ($stepDefinitions as $index => $definition) {
                $step = ApprovalStep::query()->create([
                    'approval_id' => $approval->id,
                    'position' => $index + 1,
                    'approver_member_id' => $definition['approver_member_id'] ?? null,
                    'min_role' => $definition['min_role'] ?? null,
                    'status' => ApprovalStep::STATUS_WAITING,
                ]);

                if ($step->approver_member_id === null && $step->min_role === null) {
                    $step->forceFill(['min_role' => SuiteMember::ROLE_ADMIN])->save();
                }

                if ($index === 0) {
                    $approval->forceFill(['current_step_id' => $step->id])->save();
                }
            }

            ApprovalAction::query()->create([
                'approval_id' => $approval->id,
                'user_id' => $requester?->user_id,
                'action' => ApprovalAction::ACTION_SUBMITTED,
                'note' => $title,
                'acted_at' => now(),
            ]);

            return $approval->fresh();
        });
    }

    public function decide(Approval $approval, SuiteMember $member, bool $approve, ?string $note = null): Approval
    {
        if ($approval->status !== Approval::STATUS_PENDING) {
            throw ValidationException::withMessages(['approval' => ['This request has already been decided.']]);
        }

        // Checked before eligibility: a requester named on a step must still be
        // blocked, not waved through as "ineligible".
        if ((int) $approval->requested_by_member_id === (int) $member->id) {
            throw ValidationException::withMessages(['approval' => ['You cannot approve your own request.']]);
        }

        $step = ApprovalStep::query()->find($approval->current_step_id);

        if ($step === null || ! $step->appliesTo($member)) {
            abort(403, 'You are not the approver for the current step.');
        }

        ApprovalAction::query()->create([
            'approval_id' => $approval->id,
            'step_id' => $step->id,
            'user_id' => $member->user_id,
            'action' => $approve ? ApprovalAction::ACTION_APPROVED : ApprovalAction::ACTION_REJECTED,
            'note' => $note,
            'acted_at' => now(),
        ]);

        if (! $approve) {
            $step->forceFill([
                'status' => ApprovalStep::STATUS_REJECTED,
                'decided_by_member_id' => $member->id,
                'decided_at' => now(),
                'note' => $note,
            ])->save();

            $approval->forceFill([
                'status' => Approval::STATUS_REJECTED,
                'decided_at' => now(),
            ])->save();

            return $approval->fresh();
        }

        $step->forceFill([
            'status' => ApprovalStep::STATUS_APPROVED,
            'decided_by_member_id' => $member->id,
            'decided_at' => now(),
            'note' => $note,
        ])->save();

        $next = ApprovalStep::query()
            ->where('approval_id', $approval->id)
            ->where('status', ApprovalStep::STATUS_WAITING)
            ->orderBy('position')
            ->first();

        if ($next === null) {
            $approval->forceFill([
                'status' => Approval::STATUS_APPROVED,
                'current_step_id' => null,
                'decided_at' => now(),
            ])->save();

            return $approval->fresh();
        }

        $approval->forceFill(['current_step_id' => $next->id])->save();

        return $approval->fresh();
    }

    public function cancel(Approval $approval, SuiteMember $member, ?string $note = null): Approval
    {
        if ($approval->status !== Approval::STATUS_PENDING) {
            throw ValidationException::withMessages(['approval' => ['This request has already been decided.']]);
        }

        if ((int) $approval->requested_by_member_id !== (int) $member->id && ! $member->atLeast(SuiteMember::ROLE_ADMIN)) {
            abort(403, 'Only the requester or an admin can cancel a request.');
        }

        ApprovalAction::query()->create([
            'approval_id' => $approval->id,
            'user_id' => $member->user_id,
            'action' => ApprovalAction::ACTION_CANCELLED,
            'note' => $note,
            'acted_at' => now(),
        ]);

        $approval->forceFill([
            'status' => Approval::STATUS_CANCELLED,
            'decided_at' => now(),
        ])->save();

        return $approval->fresh();
    }
}
