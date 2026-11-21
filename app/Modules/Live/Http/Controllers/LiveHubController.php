<?php

namespace App\Modules\Live\Http\Controllers;

use App\Modules\Live\Http\Resources\LiveMatchResource;
use App\Modules\Live\Models\LiveMatch;
use App\Modules\Live\Models\LiveViewEvent;
use App\Modules\Live\Services\LiveMatchService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The sports front door: what is on air, what kicks off next and what has already
 * finished — and, for one viewer, whether they may press play.
 *
 * The schedule is public and cacheable because a fixture list is not secret. The
 * playback address is never cached, because the answer changes with the viewer.
 */
class LiveHubController extends Controller
{
    /**
     * GET /live
     */
    public function index(Request $request, LiveMatchService $live): JsonResponse
    {
        $sport = (string) $request->query('sport', 'all');
        $limit = min(50, max(1, (int) $request->query('limit', 20)));

        $base = fn () => LiveMatch::query()->published()->forSport($sport);

        $onAir = $base()->onAir()->with('bookingEvent:id,slug,title')->get();
        $upcoming = $base()->upcoming()->limit($limit)->get();
        $results = $base()->with('bookingEvent:id,slug,title')
            ->where('starts_at', '>=', now()->subDays(7))
            ->finished()
            ->limit($limit)
            ->get();

        return response()->json([
            'data' => [
                'sports' => $live->sports(),
                'live' => LiveMatchResource::collection($onAir)->resolve($request),
                'upcoming' => LiveMatchResource::collection($upcoming)->resolve($request),
                'results' => LiveMatchResource::collection($results)->resolve($request),
                'featured' => LiveMatchResource::collection(
                    $base()->where('is_featured', true)->orderBy('starts_at')->limit(5)->get()
                )->resolve($request),
            ],
        ]);
    }

    /**
     * GET /live/{match:slug}
     *
     * What one viewer may watch right now. The feed address is the only field here that
     * a denied viewer never receives, so a members-only simulcast cannot be scraped out
     * of an unrelated key.
     */
    public function show(Request $request, LiveMatch $match, LiveMatchService $live): JsonResponse
    {
        abort_unless($match->isPublished(), 404);

        return response()->json([
            'data' => $live->viewFor($match, $request->user()) + [
                'card' => (new LiveMatchResource($match))->resolve($request),
            ],
        ]);
    }

    /**
     * POST /live/{match:slug}/watch
     *
     * Counted server-side from the viewer's own claim, once per window, so the number
     * an operator quotes to a broadcaster has evidence behind it.
     */
    public function watch(Request $request, LiveMatch $match, LiveMatchService $live): JsonResponse
    {
        abort_unless($match->isPublished(), 404);

        $validated = $request->validate([
            'kind' => ['nullable', 'string', Rule::in(LiveViewEvent::KINDS)],
        ]);

        $access = $live->accessFor($match, $request->user());

        if (! $access['allowed']) {
            return response()->json([
                'error' => [
                    'message' => 'This feed is not open to you yet.',
                    'code' => $access['reason'],
                ],
            ], 403);
        }

        $counted = $live->recordView($match, $request->user(), $request);

        return response()->json([
            'data' => [
                'counted' => $counted,
                'views_count' => (int) $match->fresh()->views_count,
                'watching_now' => $live->watchingNow($match),
                'kind' => $validated['kind'] ?? LiveViewEvent::KIND_WATCH,
            ],
        ], 202);
    }
}
