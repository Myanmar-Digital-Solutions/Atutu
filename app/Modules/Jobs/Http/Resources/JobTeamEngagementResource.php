<?php

namespace App\Modules\Jobs\Http\Resources;

use App\Modules\Jobs\Models\JobTeamEngagement;
use App\Modules\Users\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin JobTeamEngagement
 */
class JobTeamEngagementResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();

        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'kind' => $this->kind,
            'status' => $this->status,
            'message' => $this->message,
            'proposed_amount' => $this->proposed_amount,
            'agreed_amount' => $this->agreed_amount,
            'currency' => $this->currency,
            'gross' => $this->gross,
            'platform_fee' => $this->platform_fee,
            'net' => $this->net,
            'payout_plan' => $this->payout_plan ?? [],
            'team' => $this->whenLoaded('team', fn () => $this->team === null ? null : [
                'id' => $this->team->id,
                'name' => $this->team->name,
                'slug' => $this->team->slug,
                'avatar_url' => $this->team->avatar_url,
            ]),
            'job' => $this->whenLoaded('job', fn () => $this->job === null ? null : [
                'id' => $this->job->id,
                'title' => $this->job->title,
                'slug' => $this->job->slug,
                'company' => $this->job->company,
                'location' => $this->job->location,
                'employment_type' => $this->job->employment_type,
                'category' => $this->job->category,
                'salary_min' => $this->job->salary_min,
                'salary_max' => $this->job->salary_max,
                'currency' => $this->job->currency,
            ]),
            'hire_request' => $this->whenLoaded('hireRequest', fn () => $this->hireRequest === null ? null : [
                'id' => $this->hireRequest->id,
                'code' => $this->hireRequest->code,
                'title' => $this->hireRequest->title,
                'profession' => $this->hireRequest->profession,
                'status' => $this->hireRequest->status,
                'currency' => $this->hireRequest->currency,
                'budget_min' => $this->hireRequest->budget_min,
                'budget_max' => $this->hireRequest->budget_max,
            ]),
            'lead' => $this->whenLoaded('lead', fn () => $this->lead === null ? null : [
                'id' => $this->lead->id,
                'name' => $this->lead->displayName(),
                'avatar_url' => $this->lead->avatar_url,
            ]),
            'applied_by' => $this->whenLoaded('applicant', fn () => $this->applicant === null ? null : [
                'id' => $this->applicant->id,
                'name' => $this->applicant->displayName(),
                'avatar_url' => $this->applicant->avatar_url,
            ]),
            'can_withdraw' => $viewer !== null
                && $this->status === JobTeamEngagement::STATUS_APPLIED
                && ($this->applied_by === $viewer->id || $this->lead_user_id === $viewer->id),
            'can_review' => $viewer instanceof User
                && $this->status === JobTeamEngagement::STATUS_COMPLETED
                && $this->isEmployer($viewer),
            'applied_at' => optional($this->applied_at)->toIso8601String(),
            'accepted_at' => optional($this->accepted_at)->toIso8601String(),
            'completed_at' => optional($this->completed_at)->toIso8601String(),
            'withdrawn_at' => optional($this->withdrawn_at)->toIso8601String(),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }

    private function isEmployer(User $viewer): bool
    {
        if ($this->kind === JobTeamEngagement::KIND_JOB) {
            return $this->job !== null && $this->job->isOwnedBy($viewer);
        }

        return $this->hireRequest !== null && $this->hireRequest->isOwnedBy($viewer);
    }
}
