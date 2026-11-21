<?php

namespace App\Modules\Awards\Services;

use App\Modules\Awards\Events\VoteTallyUpdated;
use App\Modules\Awards\Models\AwardCategory;
use App\Modules\Awards\Models\AwardNominee;
use App\Modules\Awards\Models\AwardVote;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Turns the vote ledger into the numbers a ballot screen shows.
 *
 * The `votes_count` column on a nominee is a cache of a SUM, not the record: it exists
 * so a hundred-thousand-vote ballot renders from one indexed read instead of an
 * aggregate per row. Every refresh recomputes from the ledger, so a counter that drifts
 * is corrected by the next vote rather than staying wrong.
 */
final class VoteTallyService
{
    /**
     * Recompute one nominee's published total straight from the ledger.
     */
    public function refresh(AwardNominee $nominee): int
    {
        $total = (int) AwardVote::query()
            ->where('award_nominee_id', $nominee->id)
            ->sum('weight');

        if ((int) $nominee->votes_count !== $total) {
            $nominee->forceFill(['votes_count' => $total])->save();
        }

        return $total;
    }

    /**
     * Every total in a category, in one query.
     *
     * @return array<int, int> nominee id => votes
     */
    public function forCategory(AwardCategory $category): array
    {
        $nomineeIds = $category->nominees()->pluck('award_nominees.id');

        if ($nomineeIds->isEmpty()) {
            return [];
        }

        $sums = AwardVote::query()
            ->whereIn('award_nominee_id', $nomineeIds)
            ->groupBy('award_nominee_id')
            ->selectRaw('award_nominee_id, SUM(weight) as votes')
            ->pluck('votes', 'award_nominee_id')
            ->map(fn ($votes) => (int) $votes)
            ->all();

        return $nomineeIds->mapWithKeys(fn ($id) => [(int) $id => $sums[(int) $id] ?? 0])->all();
    }

    /**
     * A category's standings, highest first.
     *
     * @return Collection<int, array{nominee_id: int, votes: int, share_bps: int}>
     */
    public function standings(AwardCategory $category): Collection
    {
        $tally = $this->forCategory($category);
        $total = array_sum($tally);

        return collect($tally)
            ->map(fn (int $votes, int $id) => [
                'nominee_id' => $id,
                'votes' => $votes,
                'share_bps' => $total > 0 ? (int) round($votes * 10_000 / $total) : 0,
            ])
            ->sortByDesc('votes')
            ->values();
    }

    /**
     * Publish a tally to the second screen, at most once per throttle window.
     *
     * A vote cast in a burst would otherwise push one socket frame each, and a show
     * that crashes its realtime channel during the finale loses the one thing the
     * interactive layer was built for.
     */
    public function broadcast(AwardNominee $nominee, int $eventId): void
    {
        if (! (bool) config('atutu.awards.tally.live_counts', true)) {
            return;
        }

        $seconds = max(1, (int) config('atutu.awards.tally.broadcast_throttle_seconds', 10));

        RateLimiter::attempt(
            'awards-tally:'.$nominee->id,
            1,
            function () use ($nominee, $eventId): void {
                $total = $this->refresh($nominee);
                $category = $nominee->category;
                $sum = $category === null ? $total : max($total, array_sum($this->forCategory($category)));

                // The ballot is already in the ledger and the number above is summed
                // from it, so a frame the broadcaster never delivered is decoration
                // that missed, not a vote that failed. Throwing here would tell a member
                // their vote was rejected just after it was counted.
                try {
                    event(new VoteTallyUpdated($nominee, [
                        'nominee_id' => (int) $nominee->id,
                        'votes' => $total,
                        'category_total' => $sum,
                        'live' => true,
                    ], $eventId));
                } catch (Throwable $exception) {
                    Log::warning('Awards tally broadcast failed.', [
                        'nominee_id' => (int) $nominee->id,
                        'event_id' => $eventId,
                        'error' => $exception->getMessage(),
                    ]);
                }
            },
            $seconds,
        );
    }

    /**
     * Cached read for the ballot screen, which is polled by everyone at once.
     *
     * @return array<int, int>
     */
    public function cachedForCategory(AwardCategory $category): array
    {
        $seconds = (int) config('atutu.awards.tally.cache_seconds', 10);

        if ($seconds <= 0) {
            return $this->forCategory($category);
        }

        return Cache::remember(
            'awards-tally:'.$category->id.':'.$category->updated_at?->getTimestamp(),
            $seconds,
            fn (): array => $this->forCategory($category),
        );
    }
}
