<?php

declare(strict_types=1);

namespace App\Modules\GrabIT\Http\Controllers;

use App\Modules\GrabIT\Sources\YoutubeSource;
use App\Modules\GrabIT\Support\SourceRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Find a video by words instead of by paste.
 *
 * Only YouTube is searched, because that is the one site whose public results the
 * engine can read without a key of its own — and when an operator switches search
 * off, the screen still works: it answers "nothing found" rather than pretending the
 * feature exists. Results are never stored; a member who wants one pastes it, and the
 * ordinary link path takes over.
 */
class SearchController extends GrabitController
{
    public function __construct(private readonly SourceRegistry $sources) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['required', 'string', 'min:1', 'max:120'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:25'],
        ]);

        $limit = min(
            (int) ($validated['limit'] ?? 10),
            max(1, (int) config('grabit.sources.search_limit', 18)),
        );

        $youtube = null;

        foreach ($this->sources->all() as $source) {
            if ($source instanceof YoutubeSource) {
                $youtube = $source;

                break;
            }
        }

        $available = $youtube !== null
            && $youtube->enabled()
            && (bool) config('grabit.sources.search', true);

        return response()->json([
            'data' => $available ? $youtube->search((string) $validated['q'], $limit) : [],
            'meta' => [
                'query' => (string) $validated['q'],
                'available' => $available,
            ],
        ]);
    }
}
