<?php

namespace App\Modules\Cinema\Http\Controllers;

use App\Modules\Cinema\Http\Resources\CinemaMovieResource;
use App\Modules\Cinema\Http\Resources\CinemaShowtimeResource;
use App\Modules\Cinema\Http\Resources\CinemaVenueResource;
use App\Modules\Cinema\Models\CinemaMovie;
use App\Modules\Cinema\Models\CinemaShowtime;
use App\Modules\Cinema\Models\CinemaVenue;
use App\Modules\Cinema\Models\CinemaWatchlistEntry;
use App\Modules\Cinema\Services\CinemaTicketingService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CinemaCatalogController extends Controller
{
    public function meta(): JsonResponse
    {
        $genres = CinemaMovie::query()
            ->published()
            ->pluck('genres')
            ->flatten()
            ->filter()
            ->unique()
            ->sort()
            ->values();

        $venues = CinemaVenue::query()
            ->published()
            ->orderBy('name')
            ->get(['id', 'slug', 'name', 'city']);

        return response()->json([
            'cities' => CinemaVenue::query()->published()->distinct()->orderBy('city')->pluck('city')->values(),
            'venues' => $venues->map(fn (CinemaVenue $venue): array => [
                'id' => $venue->id,
                'slug' => $venue->slug,
                'name' => $venue->name,
                'city' => $venue->city,
            ])->all(),
            'genres' => $genres,
            'age_ratings' => CinemaMovie::AGE_RATINGS,
            'languages' => CinemaMovie::query()->published()->whereNotNull('language')->distinct()->orderBy('language')->pluck('language')->values(),
            'currency' => (string) config('atutu.cinema.currency', 'MMK'),
            'limits' => [
                'max_per_order' => (int) config('atutu.cinema.max_per_order', 8),
            ],
        ]);
    }

    public function venues(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'city' => ['nullable', 'string', 'max:120'],
            'featured' => ['nullable', 'boolean'],
            'sort' => ['nullable', Rule::in(['featured', 'name', 'newest'])],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = (int) ($validated['limit'] ?? config('atutu.cinema.search_limit', 20));

        $query = CinemaVenue::query()
            ->published()
            ->withCount(['showtimes as upcoming_showtimes_count' => fn (Builder $query) => $query
                ->upcoming()
                ->where('status', CinemaShowtime::STATUS_SCHEDULED)]);

        if (isset($validated['q']) && trim($validated['q']) !== '') {
            $term = '%'.addcslashes(trim($validated['q']), '%_\\').'%';
            $query->where(fn (Builder $query) => $query
                ->where('name', 'like', $term)
                ->orWhere('address', 'like', $term)
                ->orWhere('city', 'like', $term));
        }

        if (isset($validated['city']) && trim($validated['city']) !== '') {
            $query->where('city', $validated['city']);
        }

        if ($request->boolean('featured')) {
            $query->where('is_featured', true);
        }

        if (isset($validated['before_id'])) {
            $query->where('id', '<', (int) $validated['before_id']);
        }

        match ($validated['sort'] ?? null) {
            'name' => $query->orderBy('name'),
            'newest' => $query->orderByDesc('id'),
            default => $query->orderByDesc('is_featured')->orderBy('name'),
        };

        $venues = $query->limit($limit)->get();

        return response()->json([
            'data' => $venues
                ->map(fn (CinemaVenue $venue) => (new CinemaVenueResource($venue))->resolve($request))
                ->all(),
            'meta' => [
                'next_before_id' => $venues->count() === $limit ? $venues->last()->id : null,
            ],
        ]);
    }

    public function venue(Request $request, CinemaVenue $venue): JsonResponse
    {
        abort_unless($venue->isPublished(), 404);

        $venue->load([
            'showtimes' => fn ($query) => $query
                ->where('status', CinemaShowtime::STATUS_SCHEDULED)
                ->where('starts_at', '>=', now())
                ->with('movie')
                ->orderBy('starts_at')
                ->limit(100),
        ]);

        return response()->json(
            (new CinemaVenueResource($venue))->resolve($request),
        );
    }

    public function seatMap(Request $request, CinemaShowtime $showtime, CinemaTicketingService $cinema): JsonResponse
    {
        $showtime->loadMissing(['movie', 'venue']);

        abort_unless($showtime->venue?->isPublished(), 404);
        abort_unless($showtime->movie?->isPublished(), 404);

        $map = $cinema->seatMap($showtime);

        return response()->json([
            'showtime_id' => $showtime->id,
            'screen_name' => $showtime->screen_name,
            'starts_at' => optional($showtime->starts_at)->toIso8601String(),
            'base_price' => (int) $showtime->base_price,
            'currency' => (string) $showtime->currency,
            'is_on_sale' => $showtime->isOnSale(),
            'is_sold_out' => $showtime->isSoldOut(),
            'can_join_waitlist' => $showtime->canAcceptWaitlist(),
            ...$map,
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'genre' => ['nullable', 'string', 'max:40'],
            'city' => ['nullable', 'string', 'max:120'],
            'featured' => ['nullable', 'boolean'],
            'sort' => ['nullable', Rule::in(['featured', 'newest', 'title'])],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = (int) ($validated['limit'] ?? config('atutu.cinema.search_limit', 20));

        $query = CinemaMovie::query()
            ->published()
            ->withCount(['showtimes as upcoming_showtimes_count' => fn (Builder $query) => $query
                ->upcoming()
                ->where('status', CinemaShowtime::STATUS_SCHEDULED)]);

        if (isset($validated['q']) && trim($validated['q']) !== '') {
            $term = '%'.addcslashes(trim($validated['q']), '%_\\').'%';
            $query->where(fn (Builder $query) => $query
                ->where('title', 'like', $term)
                ->orWhere('synopsis', 'like', $term)
                ->orWhere('language', 'like', $term));
        }

        if (isset($validated['genre']) && trim($validated['genre']) !== '') {
            $query->whereJsonContains('genres', $validated['genre']);
        }

        if (isset($validated['city']) && trim($validated['city']) !== '') {
            $query->whereHas('showtimes.venue', fn (Builder $query) => $query
                ->where('city', $validated['city'])
                ->where('status', CinemaVenue::STATUS_PUBLISHED));
        }

        if ($request->boolean('featured')) {
            $query->where('is_featured', true);
        }

        if (isset($validated['before_id'])) {
            $query->where('id', '<', (int) $validated['before_id']);
        }

        match ($validated['sort'] ?? null) {
            'newest' => $query->orderByDesc('id'),
            'title' => $query->orderBy('title'),
            default => $query->orderByDesc('is_featured')->orderByDesc('id'),
        };

        $movies = $query->limit($limit)->get();
        $this->attachWatchlist($request, $movies->pluck('id')->all());

        return response()->json([
            'data' => $movies
                ->map(fn (CinemaMovie $movie) => (new CinemaMovieResource($movie))->resolve($request))
                ->all(),
            'meta' => [
                'next_before_id' => $movies->count() === $limit ? $movies->last()->id : null,
            ],
        ]);
    }

    public function show(Request $request, CinemaMovie $movie): JsonResponse
    {
        abort_unless($movie->isPublished(), 404);

        $movie->load([
            'showtimes' => fn ($query) => $query
                ->where('status', CinemaShowtime::STATUS_SCHEDULED)
                ->where('starts_at', '>=', now())
                ->with('venue')
                ->orderBy('starts_at')
                ->limit(50),
        ]);

        $this->attachWatchlist($request, [$movie->id]);

        return response()->json(
            (new CinemaMovieResource($movie))->resolve($request),
        );
    }

    public function showtimes(Request $request, CinemaMovie $movie): JsonResponse
    {
        abort_unless($movie->isPublished(), 404);

        $validated = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'city' => ['nullable', 'string', 'max:120'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = CinemaShowtime::query()
            ->where('cinema_movie_id', $movie->id)
            ->where('status', CinemaShowtime::STATUS_SCHEDULED)
            ->with(['venue', 'movie'])
            ->when(isset($validated['date']), fn (Builder $query) => $query
                ->whereDate('starts_at', $validated['date']))
            ->when(! isset($validated['date']), fn (Builder $query) => $query
                ->where('starts_at', '>=', now()))
            ->when(isset($validated['city']), fn (Builder $query) => $query
                ->whereHas('venue', fn (Builder $query) => $query
                    ->where('city', $validated['city'])
                    ->where('status', CinemaVenue::STATUS_PUBLISHED)))
            ->orderBy('starts_at')
            ->limit((int) ($validated['limit'] ?? 60));

        $showtimes = $query->get();

        return response()->json([
            'data' => $showtimes
                ->map(fn (CinemaShowtime $showtime) => (new CinemaShowtimeResource($showtime))->resolve($request))
                ->all(),
        ]);
    }

    public function quote(Request $request, CinemaMovie $movie, CinemaTicketingService $cinema): JsonResponse
    {
        abort_unless($movie->isPublished(), 404);

        $validated = $request->validate([
            'showtime_id' => ['required', 'integer'],
            'quantity' => ['required', 'integer', 'min:1', 'max:'.(int) config('atutu.cinema.max_per_order', 8)],
        ]);

        /** @var CinemaShowtime $showtime */
        $showtime = CinemaShowtime::query()
            ->where('cinema_movie_id', $movie->id)
            ->whereKey($validated['showtime_id'])
            ->firstOrFail();

        return response()->json(
            $cinema->quote($showtime, (int) $validated['quantity']),
        );
    }

    /**
     * @param  list<int>  $movieIds
     */
    private function attachWatchlist(Request $request, array $movieIds): void
    {
        if ($request->user() === null || $movieIds === []) {
            return;
        }

        $watched = CinemaWatchlistEntry::query()
            ->where('user_id', $request->user()->id)
            ->whereIn('cinema_movie_id', $movieIds)
            ->pluck('cinema_movie_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $request->attributes->set('cinema_watchlist_ids', $watched);
    }
}
