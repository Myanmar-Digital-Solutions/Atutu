<?php

namespace App\Modules\Dining\Http\Controllers;

use App\Modules\Dining\Http\Resources\DiningVenueResource;
use App\Modules\Dining\Models\DiningVenue;
use App\Modules\Dining\Services\DiningReservationService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class DiningCatalogController extends Controller
{
    public function meta(): JsonResponse
    {
        return response()->json([
            'cities' => DiningVenue::query()->published()->distinct()->orderBy('city')->pluck('city')->values(),
            'cuisines' => DiningVenue::query()->published()->distinct()->orderBy('cuisine')->pluck('cuisine')->values(),
            'price_levels' => [1, 2, 3, 4],
            'currency' => (string) config('atutu.dining.currency', 'MMK'),
            'limits' => [
                'max_party' => (int) config('atutu.dining.max_party', 12),
                'advance_days' => (int) config('atutu.dining.advance_days', 60),
                'slot_minutes' => (int) config('atutu.dining.slot_minutes', 30),
                'open_time' => (string) config('atutu.dining.open_time', '10:00'),
                'close_time' => (string) config('atutu.dining.close_time', '22:00'),
            ],
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'city' => ['nullable', 'string', 'max:120'],
            'cuisine' => ['nullable', 'string', 'max:80'],
            'price_level' => ['nullable', 'integer', 'between:1,4'],
            'featured' => ['nullable', 'boolean'],
            'sort' => ['nullable', Rule::in(['featured', 'rating', 'newest'])],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = (int) ($validated['limit'] ?? config('atutu.dining.search_limit', 20));

        $query = DiningVenue::query()
            ->published()
            ->withCount('tables')
            ->with(['tables' => fn ($query) => $query->where('is_active', true)->orderBy('capacity')->orderBy('id')]);

        if (isset($validated['city']) && trim($validated['city']) !== '') {
            $query->where('city', $validated['city']);
        }

        if (isset($validated['cuisine']) && trim($validated['cuisine']) !== '') {
            $query->where('cuisine', $validated['cuisine']);
        }

        if (isset($validated['price_level'])) {
            $query->where('price_level', (int) $validated['price_level']);
        }

        if (isset($validated['q']) && trim($validated['q']) !== '') {
            $term = '%'.addcslashes(trim($validated['q']), '%_\\').'%';
            $query->where(function (Builder $query) use ($term): void {
                $query->where('name', 'like', $term)
                    ->orWhere('cuisine', 'like', $term)
                    ->orWhere('city', 'like', $term)
                    ->orWhere('area', 'like', $term)
                    ->orWhere('description', 'like', $term);
            });
        }

        if ($request->boolean('featured')) {
            $query->where('is_featured', true);
        }

        if (isset($validated['before_id'])) {
            $query->where('id', '<', (int) $validated['before_id']);
        }

        match ($validated['sort'] ?? null) {
            'rating' => $query->orderByDesc('rating_avg')->orderByDesc('reviews_count')->orderByDesc('id'),
            'newest' => $query->orderByDesc('id'),
            default => $query->orderByDesc('is_featured')->orderByDesc('rating_avg')->orderByDesc('id'),
        };

        $venues = $query->limit($limit)->get();

        return response()->json([
            'data' => $venues
                ->map(fn (DiningVenue $venue) => (new DiningVenueResource($venue))->resolve($request))
                ->all(),
            'meta' => [
                'next_before_id' => $venues->count() === $limit ? $venues->last()->id : null,
            ],
        ]);
    }

    public function show(Request $request, DiningVenue $venue): JsonResponse
    {
        abort_unless($venue->isPublished(), 404);

        $venue->load(['tables' => fn ($query) => $query->where('is_active', true)->orderBy('position')->orderBy('id')]);

        return response()->json(
            (new DiningVenueResource($venue))->resolve($request),
        );
    }

    public function availability(Request $request, DiningVenue $venue, DiningReservationService $dining): JsonResponse
    {
        abort_unless($venue->isPublished(), 404);

        $validated = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'party_size' => ['required', 'integer', 'min:1', 'max:'.(int) config('atutu.dining.max_party', 12)],
        ]);

        return response()->json(
            $dining->availability($venue, Carbon::parse($validated['date']), (int) $validated['party_size']),
        );
    }

    public function quote(Request $request, DiningVenue $venue, DiningReservationService $dining): JsonResponse
    {
        abort_unless($venue->isPublished(), 404);

        $validated = $request->validate([
            'reservation_date' => ['required', 'date_format:Y-m-d'],
            'reservation_time' => ['required', 'date_format:H:i'],
            'party_size' => ['required', 'integer', 'min:1', 'max:'.(int) config('atutu.dining.max_party', 12)],
        ]);

        return response()->json(
            $dining->quote($venue, $validated),
        );
    }
}
