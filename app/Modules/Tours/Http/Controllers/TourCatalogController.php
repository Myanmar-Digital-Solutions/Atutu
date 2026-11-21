<?php

namespace App\Modules\Tours\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Tours\Http\Resources\TourDepartureResource;
use App\Modules\Tours\Http\Resources\TourResource;
use App\Modules\Tours\Models\Tour;
use App\Modules\Tours\Models\TourDeparture;
use App\Modules\Tours\Services\TourBookingService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TourCatalogController extends Controller
{
    public function meta(): JsonResponse
    {
        return response()->json([
            'cities' => Tour::query()->published()->distinct()->orderBy('city')->pluck('city')->values(),
            'categories' => Tour::CATEGORIES,
            'currency' => (string) config('atutu.tours.currency', 'MMK'),
            'limits' => [
                'max_per_order' => (int) config('atutu.tours.max_per_order', 10),
            ],
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'city' => ['nullable', 'string', 'max:120'],
            'category' => ['nullable', Rule::in(Tour::CATEGORIES)],
            'featured' => ['nullable', 'boolean'],
            'sort' => ['nullable', Rule::in(['featured', 'price_asc', 'price_desc', 'newest'])],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = (int) ($validated['limit'] ?? config('atutu.tours.search_limit', 20));

        $query = Tour::query()
            ->published()
            ->withCount(['departures as upcoming_departures_count' => fn (Builder $query) => $query
                ->upcoming()
                ->where('status', TourDeparture::STATUS_SCHEDULED)]);

        if (isset($validated['q']) && trim($validated['q']) !== '') {
            $term = '%'.addcslashes(trim($validated['q']), '%_\\').'%';
            $query->where(fn (Builder $query) => $query
                ->where('title', 'like', $term)
                ->orWhere('summary', 'like', $term)
                ->orWhere('city', 'like', $term)
                ->orWhere('operator_name', 'like', $term));
        }

        if (isset($validated['city']) && trim($validated['city']) !== '') {
            $query->where('city', $validated['city']);
        }

        if (isset($validated['category'])) {
            $query->where('category', $validated['category']);
        }

        if ($request->boolean('featured')) {
            $query->where('is_featured', true);
        }

        if (isset($validated['before_id'])) {
            $query->where('id', '<', (int) $validated['before_id']);
        }

        match ($validated['sort'] ?? null) {
            'price_asc' => $query->orderBy('base_price')->orderByDesc('id'),
            'price_desc' => $query->orderByDesc('base_price')->orderByDesc('id'),
            'newest' => $query->orderByDesc('id'),
            default => $query->orderByDesc('is_featured')->orderByDesc('id'),
        };

        $tours = $query->limit($limit)->get();

        return response()->json([
            'data' => $tours
                ->map(fn (Tour $tour) => (new TourResource($tour))->resolve($request))
                ->all(),
            'meta' => [
                'next_before_id' => $tours->count() === $limit ? $tours->last()->id : null,
            ],
        ]);
    }

    public function show(Request $request, Tour $tour): JsonResponse
    {
        abort_unless($tour->isPublished(), 404);

        $tour->load([
            'departures' => fn ($query) => $query
                ->where('status', TourDeparture::STATUS_SCHEDULED)
                ->where('starts_at', '>=', now())
                ->orderBy('starts_at')
                ->limit(40),
        ]);

        return response()->json(
            (new TourResource($tour))->resolve($request),
        );
    }

    public function departures(Request $request, Tour $tour): JsonResponse
    {
        abort_unless($tour->isPublished(), 404);

        $validated = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $departures = $tour->departures()
            ->where('status', TourDeparture::STATUS_SCHEDULED)
            ->when(isset($validated['date']), fn (Builder $query) => $query
                ->whereDate('starts_at', $validated['date']))
            ->when(! isset($validated['date']), fn (Builder $query) => $query
                ->where('starts_at', '>=', now()))
            ->orderBy('starts_at')
            ->limit(60)
            ->get();

        return response()->json([
            'data' => $departures
                ->map(fn (TourDeparture $departure) => (new TourDepartureResource($departure))->resolve($request))
                ->all(),
        ]);
    }

    public function quote(Request $request, Tour $tour, TourBookingService $tours): JsonResponse
    {
        abort_unless($tour->isPublished(), 404);

        $validated = $request->validate([
            'departure_id' => ['required', 'integer'],
            'participants' => ['required', 'integer', 'min:1', 'max:'.(int) config('atutu.tours.max_per_order', 10)],
        ]);

        /** @var TourDeparture $departure */
        $departure = $tour->departures()->whereKey($validated['departure_id'])->firstOrFail();

        return response()->json(
            $tours->quote($tour, $departure, (int) $validated['participants']),
        );
    }
}
