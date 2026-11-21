<?php

namespace App\Modules\PointBid\Http\Resources;

use App\Modules\PointBid\Models\PointBidReview;
use App\Modules\Shared\Support\AvatarStorage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PointBidReview
 */
class PointBidReviewResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        $avatars = app(AvatarStorage::class);
        $author = $this->reviewer;

        return [
            'id' => $this->id,
            'pointbid_private_transaction_id' => $this->pointbid_private_transaction_id,
            'marketplace_listing_id' => $this->marketplace_listing_id,
            'rating' => (int) $this->rating,
            'comment' => $this->comment,
            'reviewer_role' => $this->reviewer_role,
            'visibility' => $this->visibility,
            'is_hidden' => $this->visibility === PointBidReview::VISIBILITY_HIDDEN,
            'hidden_by' => $this->when($viewer?->isAdmin() === true, $this->hidden_by),
            'hidden_at' => $this->when($viewer?->isAdmin() === true, optional($this->hidden_at)->toIso8601String()),
            'is_mine' => $viewer !== null && (int) $viewer->id === (int) $this->reviewer_id,
            'can_edit' => $viewer !== null && (int) $viewer->id === (int) $this->reviewer_id,
            'reviewer' => $author === null ? null : [
                'id' => $author->id,
                'name' => $author->displayName(),
                'username' => $author->username,
                'avatar_url' => $avatars->visibleFor($author, $viewer),
            ],
            'reviewee' => $this->reviewee === null ? null : [
                'id' => $this->reviewee->id,
                'name' => $this->reviewee->displayName(),
                'username' => $this->reviewee->username,
                'avatar_url' => $avatars->visibleFor($this->reviewee, $viewer),
            ],
            'created_at' => optional($this->created_at)->toIso8601String(),
            'updated_at' => optional($this->updated_at)->toIso8601String(),
        ];
    }
}
