<?php

namespace App\Modules\Cinema\Http\Controllers;

use App\Modules\Cinema\Http\Resources\CinemaMovieResource;
use App\Modules\Cinema\Models\CinemaMovie;
use App\Modules\Cinema\Models\CinemaWatchlistEntry;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CinemaWatchlistController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = (int) ($validated['limit'] ?? 20);

        $entries = $request->user()
            ->cinemaWatchlist()
            ->with('movie')
            ->when(isset($validated['before_id']), fn ($query) => $query->where('id', '<', (int) $validated['before_id']))
            ->latest('id')
            ->limit($limit)
            ->get();

        $request->attributes->set(
            'cinema_watchlist_ids',
            $entries->pluck('cinema_movie_id')->map(fn ($id): int => (int) $id)->all(),
        );

        return response()->json([
            'data' => $entries
                ->filter(fn (CinemaWatchlistEntry $entry): bool => $entry->movie !== null)
                ->map(fn (CinemaWatchlistEntry $entry): array => [
                    'id' => $entry->id,
                    'movie' => (new CinemaMovieResource($entry->movie))->resolve($request),
                    'created_at' => optional($entry->created_at)->toIso8601String(),
                ])
                ->values()
                ->all(),
            'meta' => [
                'next_before_id' => $entries->count() === $limit ? $entries->last()->id : null,
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'movie_slug' => ['required_without:movie_id', 'nullable', 'string', 'max:160'],
            'movie_id' => ['required_without:movie_slug', 'nullable', 'integer', 'min:1'],
        ]);

        $movie = isset($validated['movie_id'])
            ? CinemaMovie::query()->published()->findOrFail((int) $validated['movie_id'])
            : CinemaMovie::query()->published()->where('slug', (string) $validated['movie_slug'])->firstOrFail();

        /** @var CinemaWatchlistEntry $entry */
        $entry = CinemaWatchlistEntry::query()->firstOrCreate([
            'user_id' => $request->user()->id,
            'cinema_movie_id' => $movie->id,
        ]);

        $request->attributes->set('cinema_watchlist_ids', [(int) $movie->id]);

        return response()->json([
            'data' => [
                'id' => $entry->id,
                'movie' => (new CinemaMovieResource($movie))->resolve($request),
                'is_watched' => true,
            ],
        ], $entry->wasRecentlyCreated ? 201 : 200);
    }

    public function destroy(Request $request, CinemaMovie $movie): JsonResponse
    {
        $deleted = CinemaWatchlistEntry::query()
            ->where('user_id', $request->user()->id)
            ->where('cinema_movie_id', $movie->id)
            ->delete();

        return response()->json([
            'data' => [
                'movie_id' => (int) $movie->id,
                'is_watched' => false,
                'removed' => $deleted > 0,
            ],
        ]);
    }

    public function toggle(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'movie_slug' => ['required', 'string', 'max:160'],
        ]);

        $movie = CinemaMovie::query()->published()->where('slug', $validated['movie_slug'])->firstOrFail();

        $existing = CinemaWatchlistEntry::query()
            ->where('user_id', $request->user()->id)
            ->where('cinema_movie_id', $movie->id)
            ->first();

        if ($existing !== null) {
            $existing->delete();
            $watched = false;
        } else {
            CinemaWatchlistEntry::query()->create([
                'user_id' => $request->user()->id,
                'cinema_movie_id' => $movie->id,
            ]);
            $watched = true;
        }

        return response()->json([
            'data' => [
                'movie_id' => (int) $movie->id,
                'is_watched' => $watched,
            ],
        ]);
    }
}
