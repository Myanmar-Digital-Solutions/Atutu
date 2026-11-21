<?php

namespace App\Modules\Bookings\Http\Controllers;

use App\Modules\Bookings\Http\Resources\BookingPropertyResource;
use App\Modules\Bookings\Models\BookingProperty;
use App\Modules\Bookings\Models\BookingRoomType;
use App\Modules\Bookings\Services\StayBookingService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class StayCatalogController extends Controller
{
    public function meta(): JsonResponse
    {
        return response()->json([
            'cities' => BookingProperty::query()
                ->published()
                ->distinct()
                ->orderBy('city')
                ->pluck('city')
                ->values(),
            'types' => BookingProperty::TYPES,
            'cancellation_policies' => BookingProperty::POLICIES,
            'currency' => (string) config('atutu.bookings.currency', 'MMK'),
            'limits' => [
                'max_nights' => (int) config('atutu.bookings.max_nights', 30),
                'max_rooms' => (int) config('atutu.bookings.max_rooms', 5),
                'max_guests' => (int) config('atutu.bookings.max_guests', 20),
                'advance_days' => (int) config('atutu.bookings.advance_days', 365),
            ],
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'city' => ['nullable', 'string', 'max:120'],
            'type' => ['nullable', Rule::in(BookingProperty::TYPES)],
            'guests' => ['nullable', 'integer', 'min:1', 'max:50'],
            'min_price' => ['nullable', 'integer', 'min:0'],
            'max_price' => ['nullable', 'integer', 'min:0'],
            'featured' => ['nullable', 'boolean'],
            'sort' => ['nullable', Rule::in(['featured', 'price_asc', 'price_desc', 'rating', 'newest'])],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = (int) ($validated['limit'] ?? config('atutu.bookings.search_limit', 20));

        $query = BookingProperty::query()
            ->published()
            ->withCount(['roomTypes' => fn (Builder $query) => $query->where('is_active', true)])
            ->with(['roomTypes' => fn (Relation $query) => $query
                ->where('is_active', true)
                ->orderBy('position')
                ->orderBy('id')]);

        if (isset($validated['city']) && trim($validated['city']) !== '') {
            $query->where('city', $validated['city']);
        }

        if (isset($validated['type'])) {
            $query->where('type', $validated['type']);
        }

        if (isset($validated['q']) && trim($validated['q']) !== '') {
            $term = '%'.addcslashes(trim($validated['q']), '%_\\').'%';
            $query->where(function (Builder $query) use ($term): void {
                $query->where('name', 'like', $term)
                    ->orWhere('city', 'like', $term)
                    ->orWhere('area', 'like', $term)
                    ->orWhere('description', 'like', $term);
            });
        }

        if (isset($validated['guests'])) {
            $query->whereHas('roomTypes', fn (Builder $query) => $query
                ->where('is_active', true)
                ->where('max_guests', '>=', (int) $validated['guests']));
        }

        if (isset($validated['min_price'])) {
            $query->where('min_price', '>=', (int) $validated['min_price']);
        }

        if (isset($validated['max_price'])) {
            $query->where('min_price', '<=', (int) $validated['max_price']);
        }

        if ($request->boolean('featured')) {
            $query->where('is_featured', true);
        }

        if (isset($validated['before_id'])) {
            $query->where('id', '<', (int) $validated['before_id']);
        }

        match ($validated['sort'] ?? null) {
            'price_asc' => $query->orderBy('min_price')->orderByDesc('id'),
            'price_desc' => $query->orderByDesc('min_price')->orderByDesc('id'),
            'rating' => $query->orderByDesc('rating_avg')->orderByDesc('reviews_count')->orderByDesc('id'),
            'newest' => $query->orderByDesc('id'),
            default => $query->orderByDesc('is_featured')->orderByDesc('rating_avg')->orderByDesc('id'),
        };

        $properties = $query->limit($limit)->get();

        return response()->json([
            'data' => $properties
                ->map(fn (BookingProperty $property) => (new BookingPropertyResource($property))->resolve($request))
                ->all(),
            'meta' => [
                'next_before_id' => $properties->count() === $limit ? $properties->last()->id : null,
            ],
        ]);
    }

    public function show(Request $request, BookingProperty $property): JsonResponse
    {
        abort_unless($property->isPublished(), 404);

        $property->load([
            'roomTypes' => fn (Relation $query) => $query
                ->where('is_active', true)
                ->orderBy('position')
                ->orderBy('id'),
            'reviews' => fn ($query) => $query->with('user')->latest('id')->limit((int) config('atutu.bookings.reviews_limit', 20)),
        ])->loadCount(['roomTypes' => fn (Builder $query) => $query->where('is_active', true)]);

        return response()->json(
            (new BookingPropertyResource($property))->resolve($request),
        );
    }

    public function availability(Request $request, BookingProperty $property, StayBookingService $stays): JsonResponse
    {
        abort_unless($property->isPublished(), 404);

        $validated = $request->validate([
            'check_in' => ['required', 'date_format:Y-m-d'],
            'check_out' => ['required', 'date_format:Y-m-d', 'after:check_in'],
            'rooms' => ['nullable', 'integer', 'min:1'],
            'guests' => ['nullable', 'integer', 'min:1'],
        ]);

        $roomTypes = $property->roomTypes()
            ->where('is_active', true)
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        $results = $roomTypes->map(function (BookingRoomType $roomType) use ($stays, $validated): array {
            $availability = $stays->availability($roomType, $validated);
            $fitsGuests = ! isset($validated['guests'])
                || (int) $roomType->max_guests * (int) ($validated['rooms'] ?? 1) >= (int) $validated['guests'];

            return [
                'room_type_id' => $roomType->id,
                'name' => $roomType->name,
                'max_guests' => (int) $roomType->max_guests,
                'base_price' => (int) $roomType->base_price,
                'available' => $availability['available'] && $fitsGuests,
                'fits_guests' => $fitsGuests,
                'days' => $availability['days'],
            ];
        })->all();

        return response()->json([
            'data' => $results,
            'meta' => [
                'check_in' => $validated['check_in'],
                'check_out' => $validated['check_out'],
                'rooms' => (int) ($validated['rooms'] ?? 1),
                'guests' => (int) ($validated['guests'] ?? 1),
                'available' => collect($results)->contains(fn (array $row): bool => $row['available']),
            ],
        ]);
    }

    public function quote(Request $request, BookingProperty $property, StayBookingService $stays): JsonResponse
    {
        abort_unless($property->isPublished(), 404);

        $validated = $request->validate([
            'room_type_id' => ['required', 'integer'],
            'check_in' => ['required', 'date_format:Y-m-d'],
            'check_out' => ['required', 'date_format:Y-m-d', 'after:check_in'],
            'rooms' => ['nullable', 'integer', 'min:1'],
            'guests' => ['nullable', 'integer', 'min:1'],
        ]);

        /** @var BookingRoomType $roomType */
        $roomType = $property->roomTypes()->whereKey($validated['room_type_id'])->firstOrFail();

        return response()->json(
            $stays->quote($property, $roomType, $validated),
        );
    }
}
