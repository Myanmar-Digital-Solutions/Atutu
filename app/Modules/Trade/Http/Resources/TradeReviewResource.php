<?php

namespace App\Modules\Trade\Http\Resources;

use App\Modules\Trade\Models\TradeReview;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin TradeReview
 */
class TradeReviewResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'order_id' => $this->order_id,
            'rating' => (int) $this->rating,
            'quality_rating' => $this->quality_rating === null ? null : (int) $this->quality_rating,
            'communication_rating' => $this->communication_rating === null ? null : (int) $this->communication_rating,
            'shipping_rating' => $this->shipping_rating === null ? null : (int) $this->shipping_rating,
            'service_rating' => $this->service_rating === null ? null : (int) $this->service_rating,
            'body' => $this->body,
            'reply_body' => $this->reply_body,
            'replied_at' => optional($this->replied_at)->toIso8601String(),
            'is_hidden' => (bool) $this->is_hidden,
            'reviewer' => $this->whenLoaded('reviewer', fn () => $this->reviewer === null ? null : [
                'id' => $this->reviewer->id,
                'name' => $this->reviewer->displayName(),
                'username' => $this->reviewer->username,
                'avatar_url' => $this->reviewer->avatar_url,
            ]),
            'reviewer_org' => $this->whenLoaded('reviewerOrg', fn () => $this->reviewerOrg === null ? null : [
                'id' => $this->reviewerOrg->id,
                'name' => $this->reviewerOrg->name,
                'slug' => $this->reviewerOrg->slug,
            ]),
            'reviewee_org' => $this->whenLoaded('revieweeOrg', fn () => $this->revieweeOrg === null ? null : [
                'id' => $this->revieweeOrg->id,
                'name' => $this->revieweeOrg->name,
                'slug' => $this->revieweeOrg->slug,
            ]),
            'replier' => $this->whenLoaded('replier', fn () => $this->replier === null ? null : [
                'id' => $this->replier->id,
                'name' => $this->replier->displayName(),
            ]),
            'created_at' => optional($this->created_at)->toIso8601String(),
            'updated_at' => optional($this->updated_at)->toIso8601String(),
        ];
    }
}
