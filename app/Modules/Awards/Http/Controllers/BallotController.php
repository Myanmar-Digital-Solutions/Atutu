<?php

namespace App\Modules\Awards\Http\Controllers;

use App\Modules\Awards\Models\AwardCategory;
use App\Modules\Awards\Models\AwardEdition;
use App\Modules\Awards\Models\AwardNominee;
use App\Modules\Awards\Models\AwardRound;
use App\Modules\Awards\Models\AwardVote;
use App\Modules\Awards\Services\BallotService;
use App\Modules\Awards\Services\NominationService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The member's side of the vote: what is on my ballot, what I still get for nothing,
 * and what a second vote for my favourite costs.
 */
class BallotController extends Controller
{
    public function __construct(
        private readonly BallotService $ballots,
        private readonly NominationService $nominations,
    ) {}

    /**
     * The whole ballot for one ceremony in a single read, because a fan decides as
     * they scroll and a screen that re-queries the wallet per card cannot keep up.
     */
    public function ballot(Request $request, AwardEdition $edition): JsonResponse
    {
        $user = $request->user();

        abort_unless($edition->isOpen(), 404);

        $sharedRound = $this->editionRound($edition);

        $categories = $edition->categories()
            ->where('status', AwardCategory::STATUS_PUBLISHED)
            ->with(['nominees' => fn (Relation $query) => $query
                ->where('status', AwardNominee::STATUS_SHORTLISTED)
                ->orderBy('position')
                ->orderBy('id')])
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        $payload = [];

        foreach ($categories as $category) {
            $round = $category->openRound() ?? $sharedRound;
            $usage = $round === null ? ['free' => [], 'boost' => []] : $this->ballots->usageForRound($round, $user);
            $allowance = $round?->freeAllowance() ?? 0;
            $canBoost = $round !== null && $round->pricesBoosts() && (bool) config('atutu.awards.boost.enabled', true);

            $payload[] = [
                'category_id' => (int) $category->id,
                'slug' => $category->slug,
                'name' => $category->name,
                'name_myanmar' => $category->name_myanmar,
                'accepts_votes' => $category->acceptsFanVotes() && $round !== null,
                'round' => $round === null ? null : [
                    'id' => (int) $round->id,
                    'ends_at' => $round->ends_at?->toIso8601String(),
                    'votes_per_att' => (int) $round->votes_per_att,
                    'boost_max' => (int) $round->max_boost_per_member,
                    // The ballot header reads its own allowance line off these, and a
                    // season that gives a free vote every day must not be described as
                    // one that sells every vote.
                    'free_votes' => $allowance,
                    'boost_allowed' => $canBoost,
                ],
                'nominees' => $category->nominees
                    ->map(fn (AwardNominee $nominee) => $this->ballotLine(
                        $nominee,
                        $allowance,
                        $usage['free'],
                        $usage['boost'],
                        $round,
                        $canBoost,
                    ))
                    ->values()
                    ->all(),
            ];
        }

        return response()->json([
            'data' => $payload,
            'meta' => [
                'edition_id' => (int) $edition->id,
                'voting_open' => $edition->votingOpen(),
                'nominations_open' => $edition->nominationsOpen(),
                'currency' => (string) config('atutu.awards.currency', 'ATT'),
            ],
        ]);
    }

    /**
     * One ballot action. A retried request is the client's problem only while it
     * carries no Idempotency-Key; with one, the middleware replays the first answer.
     */
    public function vote(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'nominee_id' => ['required', 'integer', 'min:1'],
            'votes' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ]);

        $nominee = AwardNominee::query()->find((int) $validated['nominee_id']);

        if ($nominee === null) {
            throw ValidationException::withMessages(['nominee_id' => ['The selected nominee is invalid.']]);
        }

        $result = $this->ballots->cast(
            $nominee,
            $user,
            (int) ($validated['votes'] ?? 1),
            $request,
            trim((string) $request->header('Idempotency-Key', '')) ?: null,
        );

        return response()->json(['data' => $result], 201);
    }

    /**
     * A fan's suggestion, weeks before it means anything to the count.
     */
    public function nominate(Request $request, AwardEdition $edition): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'category_id' => ['required', 'integer', Rule::exists('award_categories', 'id')],
            'name' => ['required', 'string', 'max:160'],
            'name_myanmar' => ['nullable', 'string', 'max:160'],
            'work_title' => ['nullable', 'string', 'max:200'],
            'work_url' => ['nullable', 'url', 'max:500'],
            'vendor_id' => ['nullable', 'integer', 'min:1'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $category = AwardCategory::query()->where('award_edition_id', $edition->id)->find((int) $validated['category_id']);

        if ($category === null) {
            throw ValidationException::withMessages(['category_id' => ['The selected category is invalid.']]);
        }

        $nominee = $this->nominations->nominate($edition, $category, $user, $validated);

        return response()->json([
            'data' => [
                'id' => (int) $nominee->id,
                'name' => $nominee->name,
                'status' => $nominee->status,
                'nominations' => (int) $nominee->nominations_count,
                'category_id' => (int) $nominee->award_category_id,
            ],
            'meta' => ['existing' => $nominee->wasRecentlyCreated === false],
        ], 201);
    }

    /**
     * My own ballots, including what each one cost. Nothing here is a secret from me.
     */
    public function mine(Request $request): JsonResponse
    {
        $user = $request->user();

        $limit = min((int) ($request->integer('limit', 20) ?: 20), 100);

        $votes = AwardVote::query()
            ->with(['nominee:id,name,award_category_id', 'round:id,kind,ends_at'])
            ->where('user_id', $user->id)
            ->latest('id')
            ->limit($limit)
            ->get();

        return response()->json([
            'data' => $votes->map(fn (AwardVote $vote): array => [
                'id' => (int) $vote->id,
                'nominee_id' => (int) $vote->award_nominee_id,
                'nominee' => $vote->nominee?->name,
                'round_id' => (int) $vote->award_round_id,
                'source' => $vote->source,
                'votes' => (int) $vote->weight,
                'amount_paid' => (int) $vote->amount_paid,
                'day' => $vote->vote_day,
                'cast_at' => $vote->created_at?->toIso8601String(),
            ])->all(),
            'meta' => [
                'currency' => (string) config('atutu.awards.currency', 'ATT'),
                'total_paid' => (int) AwardVote::query()->where('user_id', $user->id)->sum('amount_paid'),
            ],
        ]);
    }

    /**
     * @param  array<int, int>  $freeUsed
     * @param  array<int, int>  $boostUsed
     * @return array<string, mixed>
     */
    private function ballotLine(
        AwardNominee $nominee,
        int $allowance,
        array $freeUsed,
        array $boostUsed,
        ?AwardRound $round,
        bool $canBoost,
    ): array {
        $freeRemaining = max(0, $allowance - ($freeUsed[(int) $nominee->id] ?? 0));
        $boostCast = $boostUsed[(int) $nominee->id] ?? 0;
        $cap = (int) ($round?->max_boost_per_member ?? 0);
        $perAtt = max(1, (int) ($round?->votes_per_att ?? 1));

        return [
            'nominee_id' => (int) $nominee->id,
            'name' => $nominee->name,
            'name_myanmar' => $nominee->name_myanmar,
            'work_title' => $nominee->work_title,
            'cover_image_url' => $nominee->cover_image_url,
            'free_remaining' => $freeRemaining,
            'boost_cast' => $boostCast,
            'boost_left' => $cap > 0 ? max(0, $cap - $boostCast) : null,
            'boost_allowed' => $canBoost && ($cap === 0 || $boostCast < $cap),
            'votes_per_att' => $perAtt,
        ];
    }

    private function editionRound(AwardEdition $edition): ?AwardRound
    {
        return AwardRound::query()
            ->where('award_edition_id', $edition->id)
            ->whereNull('award_category_id')
            ->where('kind', AwardRound::KIND_VOTE)
            ->where('status', AwardRound::STATUS_OPEN)
            ->where(fn (Builder $query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn (Builder $query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->latest('id')
            ->first();
    }
}
