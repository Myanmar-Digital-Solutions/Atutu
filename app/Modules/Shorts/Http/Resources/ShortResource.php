<?php

namespace App\Modules\Shorts\Http\Resources;

use App\Modules\Shorts\Models\Short;
use App\Modules\Shorts\Services\ShortEarnings;
use App\Modules\Shorts\Support\ShortMedia;
use App\Modules\Users\Http\Resources\UserResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Short
 */
class ShortResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        $isOwner = $viewer !== null && (int) $viewer->id === (int) $this->user_id;
        $media = app(ShortMedia::class);
        $signedUrl = $media->urlFor($this->resource);
        $posterUrl = $media->posterUrlFor($this->resource);

        return [
            'id' => $this->id,
            'caption' => $this->caption,
            'tags' => $this->tags ?? [],
            'topic' => $this->topic,
            'video' => [
                'url' => $signedUrl,
                'mime' => $this->video_mime,
                'size' => $this->video_size,
                'duration_seconds' => $this->duration_seconds,
                'width' => $this->width,
                'height' => $this->height,
            ],
            'poster_url' => $posterUrl,
            'visibility' => $this->visibility,
            'allow_comments' => (bool) $this->allow_comments,
            'creator' => $this->whenLoaded('creator', fn () => $this->creator === null
                ? null
                : (new UserResource($this->creator))->resolve($request)),
            'views_count' => (int) $this->views_count,
            'likes_count' => (int) $this->likes_count,
            'comments_count' => (int) $this->comments_count,
            'shares_count' => (int) $this->shares_count,
            'liked_by_me' => (bool) $this->getAttribute('liked_by_viewer'),
            'creator_followed' => $viewer === null ? null : (bool) $this->getAttribute('followed_by_viewer'),
            'is_owner' => $isOwner,
            // Null when tipping is closed or the viewer owns the clip, so the card can
            // draw the button without a second call per page.
            'tip_terms' => ShortEarnings::termsFor($this->resource, $viewer),
            'is_featured' => (bool) $this->is_featured,
            'is_hidden' => $this->isHidden(),
            'hidden_reason' => $this->isHidden() ? $this->hidden_reason : null,
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
