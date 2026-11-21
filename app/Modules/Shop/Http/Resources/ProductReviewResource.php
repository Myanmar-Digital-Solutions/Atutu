<?php

namespace App\Modules\Shop\Http\Resources;

use App\Modules\Shop\Models\ProductReview;
use App\Modules\Users\Http\Resources\UserResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ProductReview
 */
class ProductReviewResource extends JsonResource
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
            'images' => $this->images ?? [],
            'status' => $this->status,
            'verified_purchase' => (bool) $this->verified_purchase,
            'helpful_count' => (int) ($this->helpful_count ?? 0),
            'my_helpful' => (bool) ($this->my_helpful ?? false),
            'user' => $this->whenLoaded('user', fn () => $this->user === null
                ? null
                : (new UserResource($this->user))->resolve($request)),
            'is_mine' => $request->user() !== null && $request->user()->id === $this->user_id,
            'created_at' => optional($this->created_at)->toIso8601String(),
            'updated_at' => optional($this->updated_at)->toIso8601String(),
        ];
    }
}
