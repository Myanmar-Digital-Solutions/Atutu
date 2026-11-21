<?php

namespace App\Modules\Shorts\Services;

use App\Modules\Shorts\Models\Short;
use App\Modules\Shorts\Models\ShortFollow;
use App\Modules\Users\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * The rails a swipe list is built from.
 *
 * Every rail filters through the same visibility rule the player will apply: a rail
 * that quietly includes a clip the viewer cannot open would hand the client a card
 * that 404s mid-swipe.
 */
final class ShortFeed
{
    /**
     * @return array{items: LengthAwarePaginator<int, Short>, rail: string}
     */
    public function rail(string $rail, ?User $viewer, ?string $topic = null, ?string $creatorId = null, int $page = 1, ?int $limit = null): array
    {
        $limit = min(50, max(1, $limit ?? (int) config('atutu.shorts.feed_limit', 20)));
        $page = max(1, $page);

        $base = static fn (): Builder => Short::query()
            ->whereNull('hidden_at')
            ->with('creator:id,name,username,avatar_url,is_admin,verified_at');

        $items = match ($rail) {
            'trending' => $base()
                ->where('visibility', Short::VISIBILITY_PUBLIC)
                ->orderByDesc('likes_count')
                ->orderByDesc('views_count')
                ->orderByDesc('id'),
            'topic' => $base()
                ->where('visibility', Short::VISIBILITY_PUBLIC)
                ->when($topic !== null && $topic !== '', fn (Builder $query) => $query->where('topic', $topic))
                ->orderByDesc('id'),
            'following' => $this->following($base(), $viewer)->orderByDesc('id'),
            'creator' => $this->creatorRail($base(), $creatorId, $viewer)->orderByDesc('id'),
            'mine' => $base()->fromCreator($viewer)->orderByDesc('id'),
            default => $base()
                ->where('visibility', Short::VISIBILITY_PUBLIC)
                ->orderByDesc('is_featured')
                ->orderByDesc('id'),
        };

        /** @var LengthAwarePaginator<int, Short> $items */
        $items = $items->paginate($limit, ['*'], 'page', $page);

        return ['items' => $items, 'rail' => $rail];
    }

    /**
     * The clips of every creator this member follows — public ones plus the
     * followers-only ones, because being on that list is exactly what the tier means.
     */
    private function following(Builder $query, ?User $viewer): Builder
    {
        if ($viewer === null) {
            return $query->whereRaw('1 = 0');
        }

        $followed = ShortFollow::query()->where('follower_id', $viewer->id)->pluck('followed_id');

        return $query->whereIn('user_id', $followed)
            ->whereIn('visibility', [Short::VISIBILITY_PUBLIC, Short::VISIBILITY_FOLLOWERS]);
    }

    private function creatorRail(Builder $query, ?string $creatorId, ?User $viewer): Builder
    {
        $creatorId = (int) $creatorId;

        if ($creatorId <= 0) {
            return $query->whereRaw('1 = 0');
        }

        $query->fromCreator($creatorId);

        if ($viewer !== null && (int) $viewer->id === $creatorId) {
            return $query;
        }

        $follows = $viewer !== null
            && ShortFollow::query()->between($viewer->id, $creatorId)->exists();

        return $follows
            ? $query->whereIn('visibility', [Short::VISIBILITY_PUBLIC, Short::VISIBILITY_FOLLOWERS])
            : $query->where('visibility', Short::VISIBILITY_PUBLIC);
    }
}
