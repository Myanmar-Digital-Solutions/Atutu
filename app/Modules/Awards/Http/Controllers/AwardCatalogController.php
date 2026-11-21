<?php

namespace App\Modules\Awards\Http\Controllers;

use App\Modules\Awards\Http\Resources\AwardCategoryResource;
use App\Modules\Awards\Http\Resources\AwardEditionResource;
use App\Modules\Awards\Models\AwardCategory;
use App\Modules\Awards\Models\AwardEdition;
use App\Modules\Awards\Models\AwardNominee;
use App\Modules\Awards\Services\VoteTallyService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What anyone can see without signing in: the shortlist, the ceremony's dates and —
 * once it is legal to say so — who is winning.
 */
class AwardCatalogController extends Controller
{
    public function meta(): JsonResponse
    {
        return response()->json([
            'statuses' => AwardEdition::STATUSES,
            'judging_modes' => AwardCategory::JUDGING_MODES,
            'currency' => (string) config('atutu.awards.currency', 'ATT'),
            'limits' => [
                'list' => (int) config('atutu.awards.list_limit', 20),
                'ballot' => (int) config('atutu.awards.ballot_limit', 100),
            ],
            'boost' => (array) config('atutu.awards.boost', []),
            'live_counts' => (bool) config('atutu.awards.tally.live_counts', true),
            // The client only offers the supporters board when the platform allows a
            // member to be named on it.
            'supporters_board' => (bool) config('atutu.awards.supporters.enabled', true),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'year' => ['nullable', 'integer', 'min:1990', 'max:2999'],
            'city' => ['nullable', 'string', 'max:120'],
            'open_only' => ['nullable', 'boolean'],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = min((int) ($validated['limit'] ?? config('atutu.awards.list_limit', 20)), 50);

        $query = AwardEdition::query()
            ->publiclyListed()
            ->withCount('categories')
            ->latest('year')
            ->orderByDesc('id');

        if ($request->boolean('open_only')) {
            $query->openForVoting();
        }

        if (isset($validated['year'])) {
            $query->where('year', (int) $validated['year']);
        }

        if (isset($validated['city']) && trim($validated['city']) !== '') {
            $query->where('city', $validated['city']);
        }

        if (isset($validated['q']) && trim($validated['q']) !== '') {
            $term = '%'.addcslashes(trim($validated['q']), '%_\\').'%';
            $query->where(fn (Builder $inner) => $inner
                ->where('title', 'like', $term)
                ->orWhere('title_myanmar', 'like', $term)
                ->orWhere('description', 'like', $term));
        }

        if (isset($validated['before_id'])) {
            $query->where('id', '<', (int) $validated['before_id']);
        }

        $editions = $query->limit($limit)->get();

        return response()->json([
            'data' => $editions
                ->map(fn (AwardEdition $edition): array => (new AwardEditionResource($edition))->resolve($request))
                ->all(),
            'meta' => [
                'next_before_id' => $editions->count() === $limit ? $editions->last()->id : null,
            ],
        ]);
    }

    public function show(Request $request, AwardEdition $edition): JsonResponse
    {
        abort_unless($edition->isOpen(), 404);

        $edition->load([
            // The ceremony's broadcast is one field away, so a fan watching the show
            // can jump to the second screen without a second round trip.
            'event:id,slug',
            // One season-wide window can carry the votes for every award in it, and the
            // rules a fan reads takes its allowance and price off the ceremony itself.
            'rounds',
            'categories' => fn (Relation $query) => $query
                ->where('status', AwardCategory::STATUS_PUBLISHED)
                ->with([
                    // The category resource asks its edition whether the envelope is
                    // open, so the reveal state has to travel with the row.
                    'edition',
                    'nominees' => fn (Relation $inner) => $inner
                        ->whereIn('status', [AwardNominee::STATUS_SHORTLISTED, AwardNominee::STATUS_WINNER])
                        ->orderBy('position')
                        ->orderBy('id'),
                    'rounds',
                ])
                ->orderBy('position')
                ->orderBy('id'),
        ]);

        $data = (new AwardEditionResource($edition))->resolve($request);
        $data['categories'] = $edition->categories
            ->map(fn (AwardCategory $category): array => (new AwardCategoryResource($category))->resolve($request))
            ->all();

        return response()->json([
            'data' => $data,
            'meta' => [
                'voting_open' => $edition->votingOpen(),
                'nominations_open' => $edition->nominationsOpen(),
                'revealed' => $edition->isRevealed(),
                // Sealed counts mean the standings slot stays blank instead of failing
                // on a 403 the fan cannot act on.
                'live_counts' => (bool) config('atutu.awards.tally.live_counts', true),
                'supporters_board' => (bool) config('atutu.awards.supporters.enabled', true),
                'event_id' => $edition->booking_event_id === null ? null : (int) $edition->booking_event_id,
            ],
        ]);
    }

    public function category(Request $request, AwardCategory $category): JsonResponse
    {
        abort_unless($category->isPublished(), 404);

        $category->load([
            'edition',
            'nominees' => fn (Relation $query) => $query
                ->whereIn('status', [AwardNominee::STATUS_SHORTLISTED, AwardNominee::STATUS_WINNER])
                ->orderByDesc('votes_count')
                ->orderBy('position')
                ->orderBy('id'),
            'rounds',
        ]);

        return response()->json((new AwardCategoryResource($category))->resolve($request));
    }

    /**
     * Running totals, for the screen that shouts "38%!" The sealed answer is not here.
     */
    public function standings(Request $request, AwardCategory $category, VoteTallyService $tally): JsonResponse
    {
        abort_unless($category->isPublished(), 404);

        $edition = $category->edition;
        abort_if($edition === null, 404);

        abort_unless(
            $edition->isRevealed() || (bool) config('atutu.awards.tally.live_counts', true),
            403,
            'Standings are sealed until the reveal.',
        );

        $nominees = $category->nominees()->get()->keyBy('id');

        $rows = $tally->standings($category)
            ->map(function (array $row) use ($nominees): array {
                $nominee = $nominees->get((int) $row['nominee_id']);

                return [
                    'nominee_id' => (int) $row['nominee_id'],
                    'name' => $nominee?->name,
                    'cover_image_url' => $nominee?->cover_image_url,
                    'votes' => (int) $row['votes'],
                    'share_bps' => (int) $row['share_bps'],
                    'is_winner' => $nominee?->status === AwardNominee::STATUS_WINNER,
                ];
            })
            ->all();

        return response()->json([
            'data' => $rows,
            'meta' => [
                'category_id' => (int) $category->id,
                'revealed' => $edition->isRevealed(),
                'total_votes' => array_sum(array_column($rows, 'votes')),
            ],
        ]);
    }
}
