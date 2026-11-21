<?php

namespace App\Modules\MiniApps\Http\Resources;

use App\Modules\MiniApps\Models\BusinessReview;
use App\Modules\Users\Http\Resources\UserResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin BusinessReview
 */
class BusinessReviewResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'rating' => $this->rating,
            'comment' => $this->comment,
            'user' => $this->whenLoaded('user', fn () => $this->user === null
                ? null
                : (new UserResource($this->user))->resolve($request)),
            'is_mine' => $request->user() !== null && $request->user()->id === $this->user_id,
            'created_at' => optional($this->created_at)->toIso8601String(),
            'updated_at' => optional($this->updated_at)->toIso8601String(),
        ];
    }
}
