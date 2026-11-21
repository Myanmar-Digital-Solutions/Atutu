<?php

namespace App\Modules\Awards\Services;

use App\Modules\Awards\Http\Resources\AwardNomineeResource;
use App\Modules\Awards\Models\AwardCategory;
use App\Modules\Awards\Models\AwardEdition;
use App\Modules\Awards\Models\AwardNominee;
use App\Modules\Awards\Models\AwardResult;
use App\Modules\Awards\Models\AwardVote;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The reading side of an award show: one artist's page, the wall of opened envelopes,
 * the archive of past ceremonies, what the crowd proposed before the shortlist closed
 * and who carried their favourite the hardest.
 *
 * Nothing here decides anything. It reads what the ballot, the jury and the reveal
 * already wrote, and it is the only place that answers "who is winning" for a screen
 * that is not a single category. Which means the sealing rule lives here too: an
 * unopened envelope is described as unopened, never as an empty answer.
 */
class AwardFeedService
{
    /**
     * One artist's own page, which is where a shared award link has to land.
     *
     * Deliberately free of anything per-member: this is served from the public cache,
     * so what the viewer still has to spend comes from their ballot instead.
     *
     * @return array<string, mixed>
     */
    public function nomineeProfile(AwardNominee $nominee, Request $request): array
    {
        $nominee->load(['category.edition.event']);

        $category = $nominee->category;
        $edition = $category?->edition;
        $revealed = $edition?->isRevealed() ?? false;
        $liveCounts = (bool) config('atutu.awards.tally.live_counts', true);

        $field = $category === null
            ? collect()
            : $category->nominees()
                ->whereIn('status', [AwardNominee::STATUS_SHORTLISTED, AwardNominee::STATUS_WINNER])
                ->orderByDesc('votes_count')
                ->orderBy('position')
                ->get();

        $rank = $field->firstWhere('id', $nominee->id) === null
            ? null
            : $field->values()->search(fn (AwardNominee $row): bool => (int) $row->id === (int) $nominee->id) + 1;

        $total = (int) $field->sum(fn (AwardNominee $row): int => (int) $row->votes_count);
        $known = $revealed || $liveCounts;

        return [
            'nominee' => (new AwardNomineeResource($nominee, $revealed, $liveCounts))->resolve($request),
            'category' => $category === null ? null : [
                'id' => (int) $category->id,
                'slug' => $category->slug,
                'name' => $category->name,
                'name_myanmar' => $category->name_myanmar,
                'description' => $category->description,
                'judging_mode' => $category->judging_mode,
                'accepts_votes' => $category->acceptsFanVotes(),
                'jury_weight' => $category->juryWeight(),
            ],
            'edition' => $edition === null ? null : [
                'id' => (int) $edition->id,
                'slug' => $edition->slug,
                'title' => $edition->title,
                'title_myanmar' => $edition->title_myanmar,
                'year' => (int) $edition->year,
                'city' => $edition->city,
                'status' => $edition->status,
                'broadcaster_name' => $edition->broadcaster_name,
                'event_slug' => $edition->event?->slug,
                'currency' => $this->currency(),
                'timings' => [
                    'voting_end' => $edition->voting_ends_at?->toIso8601String(),
                    'reveal_at' => $edition->reveal_at?->toIso8601String(),
                ],
                'phase' => [
                    'nominations_open' => $edition->nominationsOpen(),
                    'voting_open' => $edition->votingOpen(),
                    'revealed' => $revealed,
                ],
            ],
            'standing' => [
                'known' => $known,
                'rank' => $known ? $rank : null,
                'votes' => $known ? (int) $nominee->votes_count : null,
                'total_votes' => $known ? $total : null,
                'share_bps' => $known && $total > 0
                    ? (int) round(((int) $nominee->votes_count) * 10_000 / $total)
                    : null,
                'behind_leader' => $known && $field->isNotEmpty()
                    ? max(0, (int) $field->first()->votes_count - (int) $nominee->votes_count)
                    : null,
            ],
            'field' => $field->map(fn (AwardNominee $row, int $index): array => [
                'nominee_id' => (int) $row->id,
                'name' => $row->name,
                'name_myanmar' => $row->name_myanmar,
                'work_title' => $row->work_title,
                'cover_image_url' => $row->cover_image_url,
                'is_winner' => $revealed && $row->status === AwardNominee::STATUS_WINNER,
                'votes' => $known ? (int) $row->votes_count : null,
                'position' => $index + 1,
            ])->values()->all(),
        ];
    }

    /**
     * The whole ceremony as a wall of envelopes, opened or not.
     *
     * @return array<string, mixed>
     */
    public function results(AwardEdition $edition, ?Carbon $at = null): array
    {
        $at ??= now();

        $categories = $edition->categories()
            ->where('status', AwardCategory::STATUS_PUBLISHED)
            ->with(['result' => fn (Relation $query) => $query
                ->where('status', AwardResult::STATUS_REVEALED)
                ->with('nominee')
                ->orderBy('placement')])
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        $rows = $categories->map(function (AwardCategory $category) use ($edition, $at): array {
            $open = $this->categoryRevealed($category, $edition, $at);
            $placements = $open ? $category->result : collect();
            $winner = $placements->firstWhere('is_winner', true) ?? $placements->first();

            return [
                'id' => (int) $category->id,
                'slug' => $category->slug,
                'name' => $category->name,
                'name_myanmar' => $category->name_myanmar,
                'icon' => $category->icon,
                'judging_mode' => $category->judging_mode,
                'revealed' => $open,
                'winner' => $winner === null ? null : $this->resultLine($winner),
                'runners_up' => $placements
                    ->reject(fn (AwardResult $result): bool => $winner !== null && (int) $result->id === (int) $winner->id)
                    ->take(3)
                    ->map(fn (AwardResult $result): array => $this->resultLine($result))
                    ->values()
                    ->all(),
            ];
        })->values()->all();

        return [
            'edition' => $this->editionLine($edition),
            'sealed' => $categories->isNotEmpty() && $categories->every(fn (AwardCategory $category): bool => ! $this->categoryRevealed($category, $edition, $at)),
            'envelopes' => [
                'total' => $categories->count(),
                'open' => $categories->filter(fn (AwardCategory $category): bool => $this->categoryRevealed($category, $edition, $at))->count(),
            ],
            'reveal_at' => $edition->reveal_at?->toIso8601String(),
            'categories' => $rows,
        ];
    }

    /**
     * Every ceremony that has already named its winners, newest first.
     *
     * @return array<string, mixed>
     */
    public function hall(?int $year, int $limit): array
    {
        $editions = AwardEdition::query()
            ->whereIn('status', [AwardEdition::STATUS_REVEALED, AwardEdition::STATUS_ARCHIVED])
            ->when($year !== null, fn ($query) => $query->where('year', $year))
            ->with([
                'results' => fn (Relation $query) => $query
                    ->where('status', AwardResult::STATUS_REVEALED)
                    ->where('is_winner', true)
                    ->with(['category:id,name,name_myanmar,position', 'nominee'])
                    ->orderBy('placement'),
            ])
            ->orderByDesc('year')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        $rows = $editions->map(fn (AwardEdition $edition): array => [
            ...$this->editionLine($edition),
            'winner_count' => $edition->results->count(),
            'winners' => $edition->results->map(fn (AwardResult $result): array => [
                'category_id' => (int) $result->award_category_id,
                'category' => $result->category?->name,
                'category_myanmar' => $result->category?->name_myanmar,
                'nominee_id' => (int) $result->award_nominee_id,
                'name' => $result->nominee?->name,
                'name_myanmar' => $result->nominee?->name_myanmar,
                'work_title' => $result->nominee?->work_title,
                'cover_image_url' => $result->nominee?->cover_image_url,
                'votes_total' => (int) $result->votes_total,
                'final_score' => (float) $result->final_score,
            ])->values()->all(),
        ])->values()->all();

        // The archive is also the place a fan learns this year is still a story in
        // progress, so the open ceremony is named rather than quietly missing.
        $next = AwardEdition::query()
            ->whereIn('status', [AwardEdition::STATUS_VOTING, AwardEdition::STATUS_JUDGING, AwardEdition::STATUS_SEALED])
            ->orderBy('year')
            ->first();

        return [
            'editions' => $rows,
            'years' => array_values(array_unique(array_column($rows, 'year'))),
            'total_winners' => array_sum(array_column($rows, 'winner_count')),
            'current' => $next === null ? null : [
                'id' => (int) $next->id,
                'slug' => $next->slug,
                'title' => $next->title,
                'year' => (int) $next->year,
                'status' => $next->status,
                'reveal_at' => $next->reveal_at?->toIso8601String(),
                'voting_open' => $next->votingOpen(),
            ],
        ];
    }

    /**
     * What the crowd proposed while the nomination window was open.
     *
     * @return array<string, mixed>
     */
    public function nominations(AwardEdition $edition, User $user, int $limit): array
    {
        $categories = $edition->categories()
            ->where('status', AwardCategory::STATUS_PUBLISHED)
            ->orderBy('position')
            ->get();

        $rows = AwardNominee::query()
            ->whereIn('award_category_id', $categories->pluck('id'))
            ->where('status', AwardNominee::STATUS_NOMINATED)
            ->orderByDesc('nominations_count')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $categoryNames = $categories->keyBy('id');

        return [
            'edition' => $this->editionLine($edition),
            'window' => [
                'open' => $edition->nominationsOpen(),
                'starts_at' => $edition->nomination_starts_at?->toIso8601String(),
                'ends_at' => $edition->nomination_ends_at?->toIso8601String(),
            ],
            'me' => [
                'used' => AwardNominee::query()
                    ->where('user_id', $user->id)
                    ->whereIn('status', [AwardNominee::STATUS_NOMINATED, AwardNominee::STATUS_SHORTLISTED])
                    ->whereIn('award_category_id', $categories->pluck('id'))
                    ->count(),
                'limit' => max(1, (int) $edition->max_nominations_per_member),
                'allowed' => $edition->allow_member_nominations,
            ],
            'totals' => [
                'people' => $rows->count(),
                'mentions' => (int) AwardNominee::query()
                    ->whereIn('award_category_id', $categories->pluck('id'))
                    ->sum('nominations_count'),
            ],
            'categories' => $categories->map(fn (AwardCategory $category): array => [
                'id' => (int) $category->id,
                'name' => $category->name,
                'name_myanmar' => $category->name_myanmar,
            ])->values()->all(),
            'rows' => $rows->map(fn (AwardNominee $nominee): array => [
                'nominee_id' => (int) $nominee->id,
                'name' => $nominee->name,
                'name_myanmar' => $nominee->name_myanmar,
                'work_title' => $nominee->work_title,
                'reason' => $nominee->bio,
                'nominations' => (int) $nominee->nominations_count,
                'category_id' => (int) $nominee->award_category_id,
                'category' => $categoryNames->get($nominee->award_category_id)?->name,
                'is_mine' => (int) $nominee->user_id === (int) $user->id,
                'proposed_at' => $nominee->created_at?->toIso8601String(),
            ])->values()->all(),
        ];
    }

    /**
     * Who spent the most support on this ceremony.
     *
     * A fan club leaderboard is the one place the app names members to each other, so
     * it publishes display names and nothing else: no phone, no wallet, no address. The
     * vote ledger is append-only, so a rank can be recomputed and never argued with.
     *
     * @return array<string, mixed>
     */
    public function supporters(AwardEdition $edition, User $user, int $limit): array
    {
        $nomineeIds = $this->nomineeIds($edition);

        if ($nomineeIds->isEmpty()) {
            return [
                'edition' => $this->editionLine($edition),
                'board' => [],
                'me' => null,
                'totals' => ['votes' => 0, 'supporters' => 0, 'boosted' => 0, 'currency' => $this->currency()],
            ];
        }

        $scoped = fn () => AwardVote::query()->whereIn('award_nominee_id', $nomineeIds);

        $top = $scoped()
            ->selectRaw('user_id, SUM(weight) as votes, SUM(amount_paid) as spent, COUNT(DISTINCT award_nominee_id) as supported')
            ->groupBy('user_id')
            ->orderByDesc('votes')
            ->orderBy('user_id')
            ->limit(max(1, min(50, $limit)))
            ->get();

        $users = User::query()->whereIn('id', $top->pluck('user_id'))->get()->keyBy('id');

        $board = $top->values()->map(function (AwardVote $row, int $index) use ($users, $user): array {
            $member = $users->get((int) $row->user_id);

            return [
                'rank' => $index + 1,
                'user_id' => (int) $row->user_id,
                // A board is public: the phone is the one field that never belongs on it.
                'name' => $member === null ? 'Atutu member' : ($member->name ?: ($member->username ? '@'.$member->username : 'Atutu member')),
                'avatar_url' => $member?->avatar_url,
                'votes' => (int) $row->votes,
                'spent' => (int) $row->spent,
                'supported' => (int) $row->supported,
                'is_me' => (int) $row->user_id === (int) $user->id,
            ];
        })->all();

        $mine = $board === [] ? null : collect($board)->firstWhere('is_me', true);

        if ($mine === null) {
            $myVotes = (int) $scoped()->where('user_id', $user->id)->sum('weight');

            if ($myVotes > 0) {
                $above = $scoped()
                    ->selectRaw('user_id, SUM(weight) as votes')
                    ->groupBy('user_id')
                    ->havingRaw('SUM(weight) > ?', [$myVotes])
                    ->pluck('votes')
                    ->count();

                $mine = [
                    'rank' => $above + 1,
                    'user_id' => (int) $user->id,
                    'name' => $user->name ?: ($user->username ? '@'.$user->username : 'Atutu member'),
                    'avatar_url' => $user->avatar_url,
                    'votes' => $myVotes,
                    'spent' => (int) $scoped()->where('user_id', $user->id)->sum('amount_paid'),
                    'supported' => (int) $scoped()->where('user_id', $user->id)->distinct()->count('award_nominee_id'),
                    'is_me' => true,
                ];
            }
        }

        return [
            'edition' => $this->editionLine($edition),
            'board' => $board,
            'me' => $mine === null ? null : [...$mine, 'on_board' => (bool) collect($board)->firstWhere('is_me', true)],
            'totals' => [
                'votes' => (int) $scoped()->sum('weight'),
                'supporters' => (int) $scoped()->distinct()->count('user_id'),
                'boosted' => (int) $scoped()->where('source', AwardVote::SOURCE_BOOST)->sum('amount_paid'),
                'currency' => $this->currency(),
            ],
        ];
    }

    /**
     * One member's own receipt: what their ballots added up to, and where the artists
     * they backed stand because of them.
     *
     * A boosted vote is a purchase, so the screen that shows it has to say what was
     * bought and what it moved. Every figure here is summed from the same ledger the
     * tally and the supporters board read, and only this member's rows are ever in
     * scope: what another fan spent stays on their own page.
     *
     * @return array<string, mixed>
     */
    public function impact(User $user, ?AwardEdition $edition = null, ?Carbon $at = null): array
    {
        $at ??= Carbon::now();
        $nomineeIds = $edition === null ? null : $this->nomineeIds($edition);

        // Qualified because the reach count below joins the catalogue tables, and a
        // bare `user_id` is on three of them.
        $scoped = fn (): Builder => AwardVote::query()
            ->where('award_votes.user_id', $user->id)
            ->when(
                $nomineeIds !== null,
                fn (Builder $query): Builder => $query->whereIn('award_votes.award_nominee_id', $nomineeIds),
            );

        $totals = $scoped()
            ->selectRaw('COALESCE(SUM(weight), 0) as votes_cast')
            ->selectRaw('COALESCE(SUM(CASE WHEN source = ? THEN weight ELSE 0 END), 0) as boost_votes', [AwardVote::SOURCE_BOOST])
            ->selectRaw('COALESCE(SUM(amount_paid), 0) as spent')
            ->selectRaw('MIN(created_at) as first_vote_at')
            ->selectRaw('MAX(created_at) as last_vote_at')
            ->first();

        $reach = $scoped()
            ->join('award_nominees', 'award_nominees.id', '=', 'award_votes.award_nominee_id')
            ->join('award_categories', 'award_categories.id', '=', 'award_nominees.award_category_id')
            ->selectRaw('COUNT(DISTINCT award_votes.award_nominee_id) as nominees')
            ->selectRaw('COUNT(DISTINCT award_nominees.award_category_id) as categories')
            ->selectRaw('COUNT(DISTINCT award_categories.award_edition_id) as editions')
            ->first();

        $votesCast = (int) ($totals->votes_cast ?? 0);
        $boostVotes = (int) ($totals->boost_votes ?? 0);

        // `day` rather than `vote_day` so the value arrives as the date string the
        // ledger holds, not a second copy of a column this method only counts.
        $days = $scoped()
            ->whereNotNull('vote_day')
            ->selectRaw('DISTINCT vote_day as day')
            ->orderByDesc('day')
            ->limit(400)
            ->pluck('day');

        $liveCounts = (bool) config('atutu.awards.tally.live_counts', true);
        $fields = [];
        $picks = [];

        $backed = $scoped()
            ->selectRaw('award_nominee_id, COALESCE(SUM(weight), 0) as votes')
            ->groupBy('award_nominee_id')
            ->orderByDesc('votes')
            ->orderBy('award_nominee_id')
            ->limit(5)
            ->pluck('votes', 'award_nominee_id');

        foreach ($backed as $nomineeId => $myVotes) {
            $nominee = AwardNominee::query()->with('category.edition')->find((int) $nomineeId);

            if ($nominee === null) {
                continue;
            }

            $category = $nominee->category;
            $night = $category?->edition;
            $revealed = $category !== null && $night !== null && $this->categoryRevealed($category, $night, $at);
            $known = $revealed || $liveCounts;

            if ($category !== null && ! isset($fields[(int) $category->id])) {
                $fields[(int) $category->id] = $category->nominees()
                    ->whereIn('status', [AwardNominee::STATUS_SHORTLISTED, AwardNominee::STATUS_WINNER])
                    ->orderByDesc('votes_count')
                    ->orderBy('position')
                    ->get(['id', 'votes_count', 'status']);
            }

            $field = $fields[(int) $category->id] ?? collect();
            $place = $field->values()->search(fn (AwardNominee $row): bool => (int) $row->id === (int) $nominee->id);
            $total = (int) $field->sum(fn (AwardNominee $row): int => (int) $row->votes_count);

            $picks[] = [
                'nominee_id' => (int) $nominee->id,
                'name' => $nominee->name,
                'name_myanmar' => $nominee->name_myanmar,
                'work_title' => $nominee->work_title,
                'cover_image_url' => $nominee->cover_image_url,
                'category_id' => $category === null ? null : (int) $category->id,
                'category' => $category?->name,
                'edition_id' => $night === null ? null : (int) $night->id,
                'edition_slug' => $night?->slug,
                // The season the receipt is filtered by is shown by its real name; a slug
                // capitalised into Title Case reads as a broken word to a fan.
                'edition_title' => $night?->title,
                'my_votes' => (int) $myVotes,
                'votes' => $known ? (int) $nominee->votes_count : null,
                'rank' => $known && $place !== false ? $place + 1 : null,
                'total_votes' => $known ? $total : null,
                'is_winner' => $revealed && $nominee->status === AwardNominee::STATUS_WINNER,
                // "One vote in five on this artist was yours" is what a paid ballot
                // earns, and it only reads honestly beside the total it moved.
                'influence_bps' => $known && (int) $nominee->votes_count > 0
                    ? (int) round(((int) $myVotes) * 10_000 / (int) $nominee->votes_count)
                    : null,
            ];
        }

        return [
            'member' => [
                'name' => $user->name ?: ($user->username ? '@'.$user->username : 'Atutu member'),
                'avatar_url' => $user->avatar_url,
            ],
            'edition' => $edition === null ? null : $this->editionLine($edition),
            'totals' => [
                'votes' => $votesCast,
                'free_votes' => max(0, $votesCast - $boostVotes),
                'boost_votes' => $boostVotes,
                'spent' => (int) ($totals->spent ?? 0),
                'currency' => $this->currency(),
                'days' => $days->count(),
                'streak' => $this->streak($days),
                'nominees' => (int) ($reach->nominees ?? 0),
                'categories' => (int) ($reach->categories ?? 0),
                'editions' => (int) ($reach->editions ?? 0),
            ],
            'first_vote_at' => $totals->first_vote_at === null ? null : Carbon::parse($totals->first_vote_at)->toIso8601String(),
            'last_vote_at' => $totals->last_vote_at === null ? null : Carbon::parse($totals->last_vote_at)->toIso8601String(),
            'picks' => $picks,
        ];
    }

    /**
     * How many days in a row this member has cast a ballot.
     *
     * A run that ended yesterday is still alive until today's vote is cast, so the
     * count starts there rather than at today and calling yesterday's supporter a
     * streak of nil.
     *
     * @param  Collection<int, string>  $days
     */
    private function streak(Collection $days): int
    {
        $cursor = Carbon::today();

        if ($days->isNotEmpty() && Carbon::parse((string) $days->first())->lt($cursor)) {
            $cursor = $cursor->subDay();
        }

        $streak = 0;

        foreach ($days as $day) {
            $date = Carbon::parse((string) $day)->toDateString();

            if ($date === $cursor->toDateString()) {
                $streak++;
                $cursor = $cursor->subDay();
            }
        }

        return $streak;
    }

    /**
     * A category's envelope is open when the operator revealed that one award — the
     * host opens them one at a time on stage — or the ceremony as a whole has reached
     * its reveal. A missing `reveal_at` is not a reveal that already happened.
     */
    private function categoryRevealed(AwardCategory $category, AwardEdition $edition, Carbon $at): bool
    {
        if ($category->result->isNotEmpty()) {
            return true;
        }

        return in_array($edition->status, [AwardEdition::STATUS_REVEALED, AwardEdition::STATUS_ARCHIVED], true)
            || ($edition->reveal_at !== null && $at->gte($edition->reveal_at));
    }

    /**
     * @return array<string, mixed>
     */
    private function resultLine(AwardResult $result): array
    {
        $nominee = $result->nominee;

        return [
            'result_id' => (int) $result->id,
            'nominee_id' => (int) $result->award_nominee_id,
            'placement' => (int) $result->placement,
            'name' => $nominee?->name,
            'name_myanmar' => $nominee?->name_myanmar,
            'work_title' => $nominee?->work_title,
            'representative_name' => $nominee?->representative_name,
            'cover_image_url' => $nominee?->cover_image_url,
            'vendor_id' => $nominee?->vendor_id === null ? null : (int) $nominee->vendor_id,
            'votes_total' => (int) $result->votes_total,
            'jury_score' => (float) $result->jury_score,
            'final_score' => (float) $result->final_score,
            'is_winner' => (bool) $result->is_winner,
            'revealed_at' => $result->revealed_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function editionLine(AwardEdition $edition): array
    {
        return [
            'id' => (int) $edition->id,
            'slug' => $edition->slug,
            'title' => $edition->title,
            'title_myanmar' => $edition->title_myanmar,
            'year' => (int) $edition->year,
            'city' => $edition->city,
            'status' => $edition->status,
            'cover_image_url' => $edition->cover_image_url,
            'host_name' => $edition->host_name,
            'broadcaster_name' => $edition->broadcaster_name,
            'event_id' => $edition->booking_event_id === null ? null : (int) $edition->booking_event_id,
            // The feed screens price a ballot in the money of the show, not the shop's,
            // so the currency travels with the ceremony rather than costing a second call.
            'currency' => $this->currency(),
        ];
    }

    /**
     * @return Collection<int, int>
     */
    private function nomineeIds(AwardEdition $edition): Collection
    {
        return AwardNominee::query()
            ->whereIn('award_category_id', $edition->categories()->pluck('award_categories.id'))
            ->pluck('id')
            ->map(fn ($id): int => (int) $id);
    }

    private function currency(): string
    {
        return (string) config('atutu.awards.currency', 'ATT');
    }
}
