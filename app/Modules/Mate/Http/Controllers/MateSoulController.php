<?php

namespace App\Modules\Mate\Http\Controllers;

use App\Modules\Mate\Models\MateMatch;
use App\Modules\Mate\Models\MateSwipe;
use App\Modules\Mate\Support\MateSoul;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The soul deck: a face, a handle, a like or a pass.
 *
 * `decide()` takes a user id rather than a card id because there is no card row — the deck is a
 * query, and the only durable fact is that this person judged that person.
 */
class MateSoulController extends Controller
{
    public function __construct(private readonly MateSoul $soul) {}

    /**
     * GET /api/v1/mate/deck
     */
    public function deck(Request $request): JsonResponse
    {
        return response()->json([
            'data' => [
                'cards' => $this->soul->deck(
                    $request->user(),
                    (string) $request->query('deck', 'soul'),
                    (int) $request->query('size', 10),
                ),
            ],
        ]);
    }

    /**
     * POST /api/v1/mate/deck
     */
    public function decide(Request $request): JsonResponse
    {
        $data = $request->validate([
            'user_id' => ['required', 'integer', 'min:1'],
            'action' => ['required', Rule::in(['like', 'super', 'pass'])],
            'deck' => ['sometimes', Rule::in(MateSwipe::DECKS)],
        ]);

        return response()->json([
            'data' => $this->soul->decide(
                $request->user(),
                (int) $data['user_id'],
                (string) $data['action'],
                (string) ($data['deck'] ?? 'soul'),
            ),
        ]);
    }

    /**
     * GET /api/v1/mate/admirers
     */
    public function admirers(Request $request): JsonResponse
    {
        return response()->json([
            'data' => ['cards' => $this->soul->admirers($request->user(), (int) $request->query('limit', 20))->values()->all()],
        ]);
    }

    /**
     * GET /api/v1/mate/matches
     */
    public function matches(Request $request): JsonResponse
    {
        return response()->json([
            'data' => ['matches' => $this->soul->matches($request->user(), (int) $request->query('limit', 50))],
        ]);
    }

    /**
     * POST /api/v1/mate/matches/{match}/archive
     *
     * A match is a fact about two decisions, so letting go hides the pair instead of deleting it;
     * the thread stays where the member can still find the messages they sent.
     */
    public function archive(Request $request, MateMatch $match): JsonResponse
    {
        abort_unless($match->otherUserId((int) $request->user()->id) !== null, 404, 'No such match.');
        $archived = ! $match->is_archived;
        $match->forceFill(['is_archived' => $archived])->save();

        return response()->json(['data' => ['match_id' => (int) $match->id, 'is_archived' => $archived]]);
    }
}
