<?php

namespace App\Modules\Learning\Http\Resources;

use App\Modules\Learning\Models\CourseReview;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin CourseReview
 */
class CourseReviewResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();

        return [
            'id' => $this->id,
            'rating' => (int) $this->rating,
            'comment' => $this->comment,
            'user' => $this->whenLoaded('user', fn () => $this->user === null ? null : [
                'id' => $this->user->id,
                'name' => $this->user->displayName(),
                'username' => $this->user->username,
                'avatar_url' => $this->user->avatar_url,
            ]),
            'is_mine' => $viewer !== null && $this->user_id === $viewer->id,
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
