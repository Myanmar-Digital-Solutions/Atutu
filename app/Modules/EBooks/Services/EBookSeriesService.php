<?php

namespace App\Modules\EBooks\Services;

use App\Modules\EBooks\Models\EBookEpisode;
use App\Modules\EBooks\Models\EBookSeries;
use App\Modules\EBooks\Models\EBookSeriesFollow;
use App\Modules\EBooks\Support\EBookStorage;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Services\ProductAccessService;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The serial half of the shelf: chapter novels updated daily, magazines on a month, cartoons
 * in parts. A run is a `Product` (so it is priced, shelved and searchable like any other
 * book) with `EBookSeries` describing how it arrives and `EBookEpisode` carrying the parts.
 *
 * Reading an episode is allowed three ways: the publisher opened it as a sample, it is inside
 * the run's free prefix, or the member holds the *run* — buying one chapter of a subscription
 * serial is not a purchase of the whole library.
 */
class EBookSeriesService
{
    public function __construct(
        private readonly ProductAccessService $access,
        private readonly EBookStorage $storage,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function browse(string $kind = EBookSeries::KIND_SERIES, int $limit = 24, int $offset = 0): array
    {
        return $this->visible($kind)
            ->with('product:id,name,author_name,image_url,price,currency,product_type')
            ->offset(max(0, $offset))
            ->limit(max(1, min(60, $limit)))
            ->get()
            ->map(fn (EBookSeries $series): array => $this->card($series))
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function show(EBookSeries $series, ?User $user = null, int $episodeLimit = 30): array
    {
        $episodes = $series->publishedEpisodes()
            ->limit(max(1, min(100, $episodeLimit)))
            ->get();

        return $series->payload() + [
            'name' => $series->product?->name,
            'author' => $series->product?->authorLine(),
            'cover_url' => $series->cover_path ?: $series->product?->image_url,
            'price' => (int) ($series->product?->effectivePrice() ?? 0),
            'currency' => $series->product?->currency ?? config('atutu.ebooks.currency', 'MMK'),
            'episode_count' => $series->publishedEpisodes()->count(),
            'latest' => $episodes->first()?->payload(),
            'episodes' => $episodes->map(fn (EBookEpisode $episode): array => $episode->payload())->all(),
            'following' => $user === null ? false : EBookSeriesFollow::query()
                ->where('user_id', $user->id)
                ->where('series_id', $series->id)
                ->exists(),
            'unread' => $user === null ? 0 : $this->unreadCount($series, $user),
            'next_update' => $this->nextUpdate($series)?->toIso8601String(),
        ];
    }

    /**
     * One episode with its text, and whether this member may read it.
     *
     * @return array<string, mixed>
     */
    public function episode(EBookEpisode $episode, ?User $user = null): array
    {
        $series = $episode->series;
        $open = $series === null ? $episode->is_free : ($series->opensFree($episode) || ($user !== null && $this->holdsRun($user, $series)));

        // The text only travels with the answer that says it may be read; a locked chapter
        // lists its title and length so the reader knows what they are waiting for.
        return $episode->payload($open) + [
            'series' => $series?->payload(),
            'series_name' => $series?->product?->name,
            'can_read' => $open,
            'locked' => ! $open,
            'file_url' => $open && $episode->file_path !== null && $episode->file_path !== ''
                ? $this->storage->temporaryUrl($episode->file_path)
                : null,
            'prev' => $this->sibling($episode, -1)?->payload(),
            'next' => $this->sibling($episode, 1)?->payload(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function follow(EBookSeries $series, User $user): array
    {
        $row = EBookSeriesFollow::query()->firstOrNew([
            'user_id' => $user->id,
            'series_id' => $series->id,
        ]);

        $row->muted = false;
        $row->last_episode_id ??= $series->latestEpisode()?->id;
        $row->save();

        return ['following' => true, 'series_id' => (int) $series->id, 'muted' => false];
    }

    /**
     * @return array<string, mixed>
     */
    public function unfollow(EBookSeries $series, User $user): array
    {
        EBookSeriesFollow::query()
            ->where('user_id', $user->id)
            ->where('series_id', $series->id)
            ->delete();

        return ['following' => false, 'series_id' => (int) $series->id];
    }

    /**
     * Silence a run without losing it. A daily serial that updates at midnight is worth
     * following and not worth a notification for, and unfollowing to achieve that would also
     * throw away the reader's place in the run.
     *
     * @return array<string, mixed>
     */
    public function mute(EBookSeries $series, User $user, bool $muted = true): array
    {
        $row = EBookSeriesFollow::query()->firstOrNew([
            'user_id' => $user->id,
            'series_id' => $series->id,
        ]);

        $row->muted = $muted;
        $row->last_episode_id ??= $series->latestEpisode()?->id;
        $row->save();

        return ['following' => true, 'series_id' => (int) $series->id, 'muted' => $muted];
    }

    /**
     * Marking where a reader got to in a run, which is what makes "3 new chapters" possible
     * tomorrow. A tap on an episode counts as reading it, so the caller does not have to send
     * a second request when the chapter opens.
     */
    public function read(EBookEpisode $episode, User $user): array
    {
        $row = EBookSeriesFollow::query()->firstOrNew([
            'user_id' => $user->id,
            'series_id' => (int) $episode->series_id,
        ]);

        $row->last_episode_id = max((int) ($row->last_episode_id ?? 0), (int) $episode->id);
        $row->save();

        $episode->forceFill(['view_count' => (int) $episode->view_count + 1])->save();

        return ['series_id' => (int) $episode->series_id, 'last_episode_id' => (int) $episode->id];
    }

    /**
     * Everything a member follows that has moved since they last looked.
     *
     * @return list<array<string, mixed>>
     */
    public function updates(User $user, int $limit = 30): array
    {
        $follows = EBookSeriesFollow::query()
            ->where('user_id', $user->id)
            ->with(['series:id,product_id,slug,kind,cadence,cover_path', 'series.product:id,name,author_name,image_url', 'lastEpisode:id,number'])
            ->latest('id')
            ->get();

        return $follows
            ->map(function (EBookSeriesFollow $follow): ?array {
                $series = $follow->series;

                if ($series === null) {
                    return null;
                }

                $since = (int) ($follow->last_episode_id ?? 0);

                $new = EBookEpisode::query()
                    ->where('series_id', $series->id)
                    ->published()
                    ->when($since > 0, fn (Builder $q) => $q->where('id', '>', $since))
                    ->orderByDesc('number')
                    ->limit(20)
                    ->get();

                if ($new->isEmpty()) {
                    return null;
                }

                return $series->payload() + [
                    'name' => $series->product?->name,
                    'author' => $series->product?->authorLine(),
                    'cover_url' => $series->cover_path ?: $series->product?->image_url,
                    'muted' => (bool) $follow->muted,
                    'last_read_episode_id' => $since > 0 ? $since : null,
                    'new_count' => $new->count(),
                    'latest' => $new->first()?->payload(),
                    'episodes' => $new->map(fn (EBookEpisode $episode): array => $episode->payload())->all(),
                ];
            })
            ->filter()
            ->take(max(1, min(60, $limit)))
            ->values()
            ->all();
    }

    /**
     * Scheduled episodes whose time has come. Called by the scheduler so a novel written the
     * night before appears at dawn without an editor at a keyboard.
     *
     * @return array<published: int>
     */
    public function publishDue(int $limit = 100): array
    {
        $due = EBookEpisode::query()
            ->unpublishedPast()
            ->limit(max(1, $limit))
            ->get();

        foreach ($due as $episode) {
            $episode->forceFill(['status' => EBookEpisode::STATUS_PUBLISHED])->save();
        }

        return ['published' => $due->count()];
    }

    /**
     * The hour a reader can expect the next part, derived from when the last one landed and
     * the cadence the publisher declared. Unknown for an irregular run rather than invented.
     */
    public function nextUpdate(EBookSeries $series): ?Carbon
    {
        $last = $series->latestEpisode()?->published_at;

        if ($last === null) {
            return null;
        }

        return match ($series->cadence) {
            EBookSeries::CADENCE_DAILY => $last->copy()->addDay(),
            EBookSeries::CADENCE_WEEKLY => $last->copy()->addWeek(),
            EBookSeries::CADENCE_MONTHLY => $last->copy()->addMonthNoOverflow(),
            default => null,
        };
    }

    public function holdsRun(User $user, EBookSeries $series): bool
    {
        $product = $series->product;

        return $product instanceof Product && $this->access->owns($user, $product);
    }

    /**
     * @return array<string, mixed>
     */
    private function card(EBookSeries $series): array
    {
        $latest = $series->publishedEpisodes()->first();

        return $series->payload() + [
            'name' => $series->product?->name,
            'author' => $series->product?->authorLine(),
            'cover_url' => $series->cover_path ?: $series->product?->image_url,
            'price' => (int) ($series->product?->effectivePrice() ?? 0),
            'currency' => $series->product?->currency ?? config('atutu.ebooks.currency', 'MMK'),
            'episode_count' => $series->publishedEpisodes()->count(),
            'latest' => $latest?->payload(),
            'next_update' => $this->nextUpdate($series)?->toIso8601String(),
        ];
    }

    private function unreadCount(EBookSeries $series, User $user): int
    {
        $follow = EBookSeriesFollow::query()
            ->where('user_id', $user->id)
            ->where('series_id', $series->id)
            ->first();

        if ($follow === null) {
            return 0;
        }

        $since = (int) ($follow->last_episode_id ?? 0);

        return EBookEpisode::query()
            ->where('series_id', $series->id)
            ->published()
            ->when($since > 0, fn (Builder $q) => $q->where('id', '>', $since))
            ->count();
    }

    /**
     * @return Collection<int, EBookEpisode>
     */
    private function neighbours(EBookEpisode $episode, int $direction): Collection
    {
        return EBookEpisode::query()
            ->where('series_id', $episode->series_id)
            ->where('status', EBookEpisode::STATUS_PUBLISHED)
            ->where('published_at', '<=', now())
            ->when($direction < 0,
                fn (Builder $q) => $q->where('number', '<', (int) $episode->number)->orderByDesc('number'),
                fn (Builder $q) => $q->where('number', '>', (int) $episode->number)->orderBy('number'),
            )
            ->limit(1)
            ->get();
    }

    private function sibling(EBookEpisode $episode, int $direction): ?EBookEpisode
    {
        return $this->neighbours($episode, $direction)->first();
    }

    /**
     * @return Builder<EBookSeries>
     */
    private function visible(string $kind): Builder
    {
        return EBookSeries::query()
            ->active()
            ->where('kind', $kind)
            ->whereHas('product', fn (Builder $q) => $q->where('is_active', true)->where('product_type', Product::TYPE_EBOOK));
    }
}
