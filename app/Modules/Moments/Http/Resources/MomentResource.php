<?php

namespace App\Modules\Moments\Http\Resources;

use App\Modules\Moments\Models\Moment;
use App\Modules\Moments\Models\MomentMedia as MomentMediaModel;
use App\Modules\Moments\Models\MomentReaction;
use App\Modules\Moments\Support\MomentMedia as MomentMediaStorage;
use App\Modules\Shared\Support\AvatarStorage;
use App\Modules\Users\Http\Resources\UserResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Moment
 */
class MomentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        $isOwner = $viewer !== null && $viewer->id === $this->user_id;
        $likes = $this->relationLoaded('reactions') ? $this->reactions : collect();
        $comments = $this->relationLoaded('comments') ? $this->comments : collect();
        $visibleTotal = $this->getAttribute('comments_visible_total');
        $commentsCount = $visibleTotal !== null
            ? (int) $visibleTotal
            : ($isOwner
                ? max((int) $this->comments_count, $comments->count())
                : $comments->count());
        $commentsShown = $this->getAttribute('comments_preview_total') ?? $comments->count();

        return [
            'id' => $this->id,
            'booking_event_id' => $this->booking_event_id === null ? null : (int) $this->booking_event_id,
            'body' => $this->body,
            'media' => $this->relationLoaded('media')
                ? $this->media->map(fn (MomentMediaModel $media) => $this->mediaPayload($media))->values()->all()
                : [],
            'location' => $this->locationPayload(),
            'visibility' => $this->visibility,
            'audience_user_ids' => $this->when(
                $isOwner && $this->relationLoaded('audience'),
                fn () => $this->audience->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
            ),
            'reminded_user_ids' => $this->when(
                $isOwner && $this->relationLoaded('reminders'),
                fn () => $this->reminders->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
            ),
            'author' => $this->whenLoaded('author', fn () => $this->author === null
                ? null
                : (new UserResource($this->author))->resolve($request)),
            'likes' => $likes
                ->map(fn (MomentReaction $reaction) => [
                    'id' => $reaction->user_id,
                    'name' => $reaction->user?->name,
                    'username' => $reaction->user?->username,
                    'type' => $reaction->type,
                    'avatar_url' => $reaction->user === null
                        ? null
                        : app(AvatarStorage::class)->visibleFor($reaction->user, $viewer),
                ])
                ->values()
                ->all(),
            'likes_count' => $likes->count(),
            'liked_by_me' => $viewer !== null && $likes->contains(
                fn (MomentReaction $reaction) => $reaction->user_id === $viewer->id,
            ),
            'my_reaction' => $viewer === null ? null : $likes
                ->first(fn (MomentReaction $reaction) => $reaction->user_id === $viewer->id)?->type,
            'reaction_counts' => $likes
                ->groupBy('type')
                ->map(fn ($group) => $group->count())
                ->all(),
            'mentions' => $this->relationLoaded('mentions')
                ? $this->mentions->map(fn ($user) => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'username' => $user->username,
                ])->values()->all()
                : [],
            'comments' => $this->whenLoaded('comments', fn () => MomentCommentResource::collection($this->comments)->resolve($request)),
            'comments_count' => $commentsCount,
            'comments_has_more' => $commentsCount > (int) $commentsShown,
            'views_count' => (int) $this->views_count,
            'is_owner' => $isOwner,
            'is_pinned' => $this->pinned_at !== null,
            'pinned_at' => optional($this->pinned_at)->toIso8601String(),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function mediaPayload(MomentMediaModel $media): array
    {
        return [
            'id' => $media->id,
            'url' => app(MomentMediaStorage::class)->urlFor($media),
            'mime' => $media->mime,
            'type' => $media->type,
            'size' => $media->size,
            'width' => $media->width,
            'height' => $media->height,
            'position' => $media->position,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function locationPayload(): ?array
    {
        if ($this->location_name === null && $this->location_lat === null && $this->location_lng === null) {
            return null;
        }

        return [
            'name' => $this->location_name,
            'latitude' => $this->location_lat,
            'longitude' => $this->location_lng,
        ];
    }
}
