<?php

namespace App\Modules\Wellness\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Wellness\Http\Resources\WellnessVenueResource;
use App\Modules\Wellness\Models\WellnessService;
use App\Modules\Wellness\Models\WellnessVenue;
use App\Modules\Wellness\Services\WellnessBookingService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class WellnessCatalogController extends Controller
{
    public function meta(): JsonResponse
    {
        return response()->json([
            'cities' => WellnessVenue::query()->published()->distinct()->orderBy('city')->pluck('city')->values(),
            'types' => WellnessVenue::TYPES,
            'currency' => (string) config('atutu.wellness.currency', 'MMK'),
            'limits' => [
                'slot_minutes' => (int) config('atutu.wellness.slot_minutes', 30),
                'advance_days' => (int) config('atutu.wellness.advance_days', 90),
            ],
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'city' => ['nullable', 'string', 'max:120'],
            'type' => ['nullable', Rule::in(WellnessVenue::TYPES)],
            'featured' => ['nullable', 'boolean'],
            'sort' => ['nullable', Rule::in(['featured', 'newest', 'name'])],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = (int) ($validated['limit'] ?? config('atutu.wellness.search_limit', 20));

        $query = WellnessVenue::query()
            ->published()
            ->withCount(['services' => fn (Builder $query) => $query->where('is_active', true)])
            ->with(['services' => fn ($query) => $query->where('is_active', true)->orderBy('position')->orderBy('id')]);

        if (isset($validated['city']) && trim($validated['city']) !== '') {
            $query->where('city', $validated['city']);
        }

        if (isset($validated['type'])) {
            $query->where('type', $validated['type']);
        }

        if (isset($validated['q']) && trim($validated['q']) !== '') {
            $term = '%'.addcslashes(trim($validated['q']), '%_\\').'%';
            $query->where(fn (Builder $query) => $query
                ->where('name', 'like', $term)
                ->orWhere('city', 'like', $term)
                ->orWhere('area', 'like', $term)
                ->orWhere('description', 'like', $term));
        }

        if ($request->boolean('featured')) {
            $query->where('is_featured', true);
        }

        if (isset($validated['before_id'])) {
            $query->where('id', '<', (int) $validated['before_id']);
        }

        match ($validated['sort'] ?? null) {
            'newest' => $query->orderByDesc('id'),
            'name' => $query->orderBy('name'),
            default => $query->orderByDesc('is_featured')->orderByDesc('id'),
        };

        $venues = $query->limit($limit)->get();

        return response()->json([
            'data' => $venues
                ->map(fn (WellnessVenue $venue) => (new WellnessVenueResource($venue))->resolve($request))
                ->all(),
            'meta' => [
                'next_before_id' => $venues->count() === $limit ? $venues->last()->id : null,
            ],
        ]);
    }

    public function show(Request $request, WellnessVenue $venue): JsonResponse
    {
        abort_unless($venue->isPublished(), 404);

        $venue->load(['services' => fn ($query) => $query->where('is_active', true)->orderBy('position')->orderBy('id')]);

        return response()->json(
            (new WellnessVenueResource($venue))->resolve($request),
        );
    }

    public function availability(Request $request, WellnessVenue $venue, WellnessBookingService $wellness): JsonResponse
    {
        abort_unless($venue->isPublished(), 404);

        $validated = $request->validate([
            'service_id' => ['required', 'integer'],
            'date' => ['required', 'date_format:Y-m-d'],
        ]);

        /** @var WellnessService $service */
        $service = $venue->services()->whereKey($validated['service_id'])->where('is_active', true)->firstOrFail();

        return response()->json(
            $wellness->availability($service, Carbon::parse($validated['date'])),
        );
    }

    public function quote(Request $request, WellnessVenue $venue, WellnessBookingService $wellness): JsonResponse
    {
        abort_unless($venue->isPublished(), 404);

        $validated = $request->validate([
            'service_id' => ['required', 'integer'],
            'appointment_date' => ['required', 'date_format:Y-m-d'],
            'start_time' => ['required', 'date_format:H:i'],
        ]);

        /** @var WellnessService $service */
        $service = $venue->services()->whereKey($validated['service_id'])->firstOrFail();

        return response()->json(
            $wellness->quote($venue, $service, Carbon::parse($validated['appointment_date']), $validated['start_time']),
        );
    }
}
