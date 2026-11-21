<?php

namespace App\Modules\Jobs\Http\Resources;

use App\Modules\Jobs\Models\JobTeamReview;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin JobTeamReview
 */
class JobTeamReviewResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'rating' => (int) $this->rating,
            'work_quality' => $this->work_quality,
            'timeliness' => $this->timeliness,
            'communication' => $this->communication,
            'comment' => $this->comment,
            'status' => $this->status,
            'engagement_id' => $this->engagement_id,
            'team' => $this->whenLoaded('team', fn () => $this->team === null ? null : [
                'id' => $this->team->id,
                'name' => $this->team->name,
                'slug' => $this->team->slug,
            ]),
            'job' => $this->whenLoaded('job', fn () => $this->job === null ? null : [
                'id' => $this->job->id,
                'title' => $this->job->title,
            ]),
            'author' => $this->whenLoaded('author', fn () => $this->author === null ? null : [
                'id' => $this->author->id,
                'name' => $this->author->displayName(),
                'avatar_url' => $this->author->avatar_url,
            ]),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
