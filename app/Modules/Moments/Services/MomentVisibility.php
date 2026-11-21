<?php

namespace App\Modules\Moments\Services;

use App\Modules\Moments\Models\Moment;
use App\Modules\Moments\Models\MomentComment;
use App\Modules\Moments\Models\MomentReaction;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\UserPrivacyService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MomentVisibility
{
    public function __construct(
        private readonly MomentFriendship $friendship,
        private readonly UserPrivacyService $privacy,
    ) {}

    public function visibleQuery(User $viewer): Builder
    {
        $blocked = $this->privacy->blockedUserIds($viewer);
        $friendIds = $this->friendship->friendIds($viewer);
        $windowGroups = $this->windowGroups($friendIds);

        $query = Moment::query()
            ->where(function (Builder $query) use ($viewer, $friendIds, $windowGroups): void {
                $query->where('user_id', $viewer->id);

                if ($friendIds === [] || $windowGroups === []) {
                    return;
                }

                $query->orWhere(function (Builder $query) use ($viewer, $friendIds, $windowGroups): void {
                    $query->whereIn('user_id', $friendIds)
                        ->where(function (Builder $query) use ($viewer): void {
                            $query->where('visibility', Moment::VISIBILITY_PUBLIC)
                                ->orWhere(function (Builder $query) use ($viewer): void {
                                    $query->where('visibility', Moment::VISIBILITY_PARTIAL)
                                        ->whereExists(function ($sub) use ($viewer): void {
                                            $sub->selectRaw('1')
                                                ->from('moment_audience')
                                                ->whereColumn('moment_audience.moment_id', 'moments.id')
                                                ->where('moment_audience.user_id', $viewer->id);
                                        });
                                })
                                ->orWhere(function (Builder $query) use ($viewer): void {
                                    $query->where('visibility', Moment::VISIBILITY_EXCLUDE)
                                        ->whereNotExists(function ($sub) use ($viewer): void {
                                            $sub->selectRaw('1')
                                                ->from('moment_audience')
                                                ->whereColumn('moment_audience.moment_id', 'moments.id')
                                                ->where('moment_audience.user_id', $viewer->id);
                                        });
                                });
                        })
                        ->where(function (Builder $query) use ($windowGroups): void {
                            foreach ($windowGroups as $days => $ids) {
                                $query->orWhere(function (Builder $query) use ($days, $ids): void {
                                    $query->whereIn('user_id', $ids);

                                    if ($days > 0) {
                                        $query->where('created_at', '>=', now()->subDays($days));
                                    }
                                });
                            }
                        });
                });
            })
            ->when($blocked !== [], fn (Builder $query) => $query->whereNotIn('user_id', $blocked));

        return $query;
    }

    public function canView(Moment $moment, User $viewer): bool
    {
        if ($moment->user_id === $viewer->id) {
            return true;
        }

        $author = $moment->relationLoaded('author')
            ? $moment->author
            : $moment->author()->first();

        if ($author === null) {
            return false;
        }

        if ($this->privacy->blockedBetween($viewer, $author)) {
            return false;
        }

        if (! $this->friendship->areFriends($viewer, $author)) {
            return false;
        }

        $days = max(0, (int) ($author->moments_visible_days ?? 0));

        if ($days > 0 && $moment->created_at !== null && $moment->created_at->lt(now()->subDays($days))) {
            return false;
        }

        return $this->audienceAllows($moment, $viewer->id);
    }

    /**
     * WeChat only shows a viewer the likes and comments from mutual friends,
     * the moment author and the viewer themselves.
     */
    public function filterInteractions(Moment $moment, User $viewer): void
    {
        if ($moment->relationLoaded('reactions')) {
            $moment->setRelation('reactions', $moment->reactions->sortBy('id')->values());
        }

        if ($moment->relationLoaded('comments')) {
            $moment->setRelation('comments', $moment->comments->sortBy('id')->values());
            $moment->setAttribute('comments_preview_total', $moment->comments->count());
        }

        if ($viewer->id === $moment->user_id) {
            return;
        }

        $allowed = $this->interactionUserIds($moment, $viewer);

        if ($moment->relationLoaded('reactions')) {
            $moment->setRelation('reactions', $moment->reactions
                ->filter(fn (MomentReaction $reaction): bool => isset($allowed[$reaction->user_id]))
                ->values());
        }

        if ($moment->relationLoaded('comments')) {
            $moment->setRelation('comments', $moment->comments
                ->filter(function (MomentComment $comment) use ($allowed, $viewer): bool {
                    return isset($allowed[$comment->user_id])
                        || (int) $comment->reply_to_user_id === $viewer->id;
                })
                ->values());
        }
    }

    public function visibleCommentsQuery(Moment $moment, User $viewer): HasMany
    {
        $query = $moment->comments()
            ->with(['user', 'replyTo'])
            ->orderBy('id');

        if ($viewer->id === $moment->user_id) {
            return $query;
        }

        $allowed = array_keys($this->interactionUserIds($moment, $viewer));

        return $query->where(function (Builder $query) use ($allowed, $viewer): void {
            $query->whereIn('user_id', $allowed)
                ->orWhere('reply_to_user_id', $viewer->id);
        });
    }

    public function canSeeComment(Moment $moment, User $viewer, MomentComment $comment): bool
    {
        if ($viewer->id === $moment->user_id || $comment->user_id === $viewer->id) {
            return true;
        }

        if ((int) $comment->reply_to_user_id === $viewer->id) {
            return true;
        }

        return in_array($comment->user_id, $this->friendship->friendIds($viewer), true);
    }

    public function visibleLikesCount(Moment $moment, User $viewer): int
    {
        if ($viewer->id === $moment->user_id) {
            return (int) $moment->reactions()->count();
        }

        return (int) $moment->reactions()
            ->whereIn('user_id', array_keys($this->interactionUserIds($moment, $viewer)))
            ->count();
    }

    /**
     * Visible comment totals for a feed page, without loading every comment.
     *
     * @param  Collection<int, Moment>  $moments
     * @return array<int, int>
     */
    public function commentTotals(Collection $moments, User $viewer): array
    {
        if ($moments->isEmpty()) {
            return [];
        }

        $allowed = array_values(array_unique(array_merge(
            array_diff($this->friendship->friendIds($viewer), [$viewer->id]),
            [$viewer->id],
        )));

        $counts = MomentComment::query()
            ->whereIn('moment_id', $moments->pluck('id')->all())
            ->where(function (Builder $query) use ($allowed, $viewer): void {
                $query->whereIn('user_id', $allowed)
                    ->orWhere('reply_to_user_id', $viewer->id);
            })
            ->selectRaw('moment_id, COUNT(*) as aggregate')
            ->groupBy('moment_id')
            ->pluck('aggregate', 'moment_id');

        $totals = [];

        foreach ($moments as $moment) {
            $totals[$moment->id] = $moment->user_id === $viewer->id
                ? (int) $moment->comments_count
                : (int) ($counts[$moment->id] ?? 0);
        }

        return $totals;
    }

    private function audienceAllows(Moment $moment, int $userId): bool
    {
        return match ($moment->visibility) {
            Moment::VISIBILITY_PUBLIC => true,
            Moment::VISIBILITY_PRIVATE => false,
            Moment::VISIBILITY_PARTIAL => $this->audienceContains($moment, $userId),
            Moment::VISIBILITY_EXCLUDE => ! $this->audienceContains($moment, $userId),
            default => false,
        };
    }

    private function audienceContains(Moment $moment, int $userId): bool
    {
        return $moment->audience()
            ->where('moment_audience.user_id', $userId)
            ->exists();
    }

    /**
     * @return array<int, list<int>>
     */
    private function windowGroups(array $friendIds): array
    {
        if ($friendIds === []) {
            return [];
        }

        $groups = [];

        User::query()
            ->whereIn('id', $friendIds)
            ->get(['id', 'moments_visible_days'])
            ->each(function (User $friend) use (&$groups): void {
                $days = max(0, (int) ($friend->moments_visible_days ?? 0));
                $groups[$days][] = $friend->id;
            });

        return $groups;
    }

    /**
     * @return array<int, true>
     */
    private function interactionUserIds(Moment $moment, User $viewer): array
    {
        $ids = array_merge(
            $this->friendship->friendIds($viewer),
            [$viewer->id, $moment->user_id],
        );

        return array_fill_keys(array_map('intval', $ids), true);
    }
}
