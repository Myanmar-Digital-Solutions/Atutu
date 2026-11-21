<?php

namespace App\Modules\Awards\Http\Controllers;

use App\Modules\Awards\Models\AwardEdition;
use App\Modules\Awards\Models\AwardNominee;
use App\Modules\Awards\Services\AwardFeedService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The screens a fan opens besides the ballot: an artist, the wall of envelopes, the
 * archive, the nomination feed and the supporters board.
 *
 * Reads only. The vote, the allowance and the wallet all stay behind the ballot, so
 * nothing on this controller can change what a ceremony decides.
 */
class AwardFeedController extends Controller
{
    public function __construct(private readonly AwardFeedService $feed) {}

    /**
     * One nominee as a page of their own, which is what a shared award link needs.
     */
    public function nominee(Request $request, AwardNominee $nominee): JsonResponse
    {
        $category = $nominee->category()->with('edition')->first();

        abort_if($category === null, 404);
        abort_unless($category->isPublished(), 404);
        // An archived night is history the hall of fame already published, so its artists
        // keep their pages after the ceremony is filed away. A draft was never shown to
        // anybody and stays invisible.
        abort_if($category->edition === null || $category->edition->status === AwardEdition::STATUS_DRAFT, 404);
        abort_unless(in_array($nominee->status, [
            AwardNominee::STATUS_SHORTLISTED,
            AwardNominee::STATUS_WINNER,
        ], true), 404);

        return response()->json([
            'data' => $this->feed->nomineeProfile($nominee, $request),
            'meta' => [
                'live_counts' => (bool) config('atutu.awards.tally.live_counts', true),
                'currency' => (string) config('atutu.awards.currency', 'ATT'),
            ],
        ]);
    }

    /**
     * Every envelope in a ceremony, opened or not.
     */
    public function results(Request $request, AwardEdition $edition): JsonResponse
    {
        // The hall of fame links to a filed-away night as well, and nothing can leak from
        // a wall whose envelopes are already open. Only a ceremony nobody has published is
        // kept off the read path.
        abort_if($edition->status === AwardEdition::STATUS_DRAFT, 404);

        return response()->json([
            'data' => $this->feed->results($edition),
            'meta' => [
                'currency' => (string) config('atutu.awards.currency', 'ATT'),
                'revealed' => $edition->isRevealed(),
            ],
        ]);
    }

    /**
     * Past ceremonies and their winners.
     */
    public function hall(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'min:1990', 'max:2999'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = min((int) ($validated['limit'] ?? config('atutu.awards.hall_limit', 24)), 50);

        return response()->json([
            'data' => $this->feed->hall(isset($validated['year']) ? (int) $validated['year'] : null, $limit),
            'meta' => [
                'currency' => (string) config('atutu.awards.currency', 'ATT'),
            ],
        ]);
    }

    /**
     * What members have proposed while nominations are still being read.
     */
    public function nominations(Request $request, AwardEdition $edition): JsonResponse
    {
        abort_unless($edition->isOpen(), 404);
        abort_unless($edition->allow_member_nominations, 404, 'This ceremony does not take fan nominations.');

        $limit = min((int) $request->integer('limit', config('atutu.awards.nomination_feed_limit', 60)) ?: 60, 100);

        return response()->json([
            'data' => $this->feed->nominations($edition, $request->user(), $limit),
            'meta' => [
                'currency' => (string) config('atutu.awards.currency', 'ATT'),
            ],
        ]);
    }

    /**
     * Who has carried a favourite the hardest, by display name only.
     */
    public function supporters(Request $request, AwardEdition $edition): JsonResponse
    {
        abort_unless($edition->isOpen(), 404);
        abort_unless((bool) config('atutu.awards.supporters.enabled', true), 404, 'The supporters board is switched off.');

        $limit = min((int) $request->integer('limit', config('atutu.awards.supporters.limit', 20)) ?: 20, 50);

        return response()->json([
            'data' => $this->feed->supporters($edition, $request->user(), $limit),
            'meta' => [
                'currency' => (string) config('atutu.awards.currency', 'ATT'),
            ],
        ]);
    }

    /**
     * A member's own voting receipt, either across every ceremony or inside one.
     *
     * The scope arrives as a query rather than a route segment because the screen is
     * the same page with a different filter, and the answer is only ever about the
     * member reading it, so nothing here may be cached.
     */
    public function impact(Request $request): JsonResponse
    {
        $key = trim((string) $request->query('edition', ''));
        $edition = null;

        if ($key !== '') {
            $edition = AwardEdition::query()->where(ctype_digit($key) ? 'id' : 'slug', $key)->firstOrFail();

            abort_unless($edition->isOpen(), 404);
        }

        return response()->json([
            'data' => $this->feed->impact($request->user(), $edition),
            'meta' => [
                'currency' => (string) config('atutu.awards.currency', 'ATT'),
                'scope' => $edition === null ? 'all' : 'edition',
            ],
        ]);
    }
}
