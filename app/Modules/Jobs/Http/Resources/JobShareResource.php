<?php

namespace App\Modules\Jobs\Http\Resources;

use App\Modules\Jobs\Models\JobShare;
use App\Modules\Jobs\Models\JobShareReward;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin JobShare
 */
class JobShareResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $job = $this->relationLoaded('job') ? $this->job : null;

        return [
            'id' => $this->id,
            'token' => $this->uuid,
            'url' => $this->shareUrl(),
            'channel' => $this->channel,
            'note' => $this->note,
            'job' => $this->when($job !== null, fn () => [
                'id' => $job->id,
                'title' => $job->title,
                'slug' => $job->slug,
                'company' => $job->company,
                'category' => $job->category,
                'location' => $job->location,
                'employment_type' => $job->employment_type,
                'salary_min' => $job->salary_min,
                'salary_max' => $job->salary_max,
                'currency' => $job->currency,
                'is_remote' => (bool) $job->is_remote,
                'is_open' => $job->isOpen(),
            ]),
            'sharer' => $this->whenLoaded('user', fn () => $this->user === null ? null : [
                'id' => $this->user->id,
                'name' => $this->user->displayName(),
                'username' => $this->user->username,
                'avatar_url' => $this->user->avatar_url,
            ]),
            'team' => $this->whenLoaded('team', fn () => $this->team === null ? null : [
                'id' => $this->team->id,
                'name' => $this->team->name,
                'profession' => $this->team->profession,
            ]),
            'clicks_count' => $this->clicks_count,
            'applications_count' => $this->applications_count,
            'hires_count' => $this->hires_count,
            'rewards' => $this->whenLoaded('rewards', fn () => $this->rewards
                ->map(fn (JobShareReward $reward) => [
                    'id' => $reward->id,
                    'user_id' => $reward->user_id,
                    'role' => $reward->role,
                    'amount' => $reward->amount,
                    'currency' => $reward->currency,
                    'status' => $reward->status,
                    'paid_at' => optional($reward->paid_at)->toIso8601String(),
                ])
                ->values()
                ->all()),
            'reward_total' => $this->whenLoaded('rewards', fn () => (int) $this->rewards
                ->where('status', JobShareReward::STATUS_PAID)
                ->sum('amount')),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
