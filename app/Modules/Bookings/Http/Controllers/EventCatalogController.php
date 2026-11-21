<?php

namespace App\Modules\Bookings\Http\Controllers;

use App\Modules\Bookings\Http\Resources\BookingEventResource;
use App\Modules\Bookings\Models\BookingEvent;
use App\Modules\Bookings\Services\TicketSalesService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class EventCatalogController extends Controller
{
    public function meta(): JsonResponse
    {
        return response()->json([
            'cities' => BookingEvent::query()
                ->published()
                ->distinct()
                ->orderBy('city')
                ->pluck('city')
                ->values(),
            'categories' => BookingEvent::CATEGORIES,
            'currency' => (string) config('atutu.tickets.currency', 'MMK'),
            'limits' => [
                'max_per_order' => (int) config('atutu.tickets.max_per_order', 10),
            ],
            'refund' => (array) config('atutu.tickets.refund', []),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'city' => ['nullable', 'string', 'max:120'],
            'category' => ['nullable', Rule::in(BookingEvent::CATEGORIES)],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'featured' => ['nullable', 'boolean'],
            'include_past' => ['nullable', 'boolean'],
            'sort' => ['nullable', Rule::in(['soonest', 'newest', 'featured'])],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = (int) ($validated['limit'] ?? config('atutu.tickets.search_limit', 20));

        $query = BookingEvent::query()
            ->published()
            ->with(['ticketTypes' => fn (Relation $query) => $query
                ->where('is_active', true)
                ->orderBy('position')
                ->orderBy('id')]);

        if (! $request->boolean('include_past')) {
            $query->where('starts_at', '>=', now()->startOfDay());
        }

        if (isset($validated['city']) && trim($validated['city']) !== '') {
            $query->where('city', $validated['city']);
        }

        if (isset($validated['category'])) {
            $query->where('category', $validated['category']);
        }

        if (isset($validated['from'])) {
            $query->where('starts_at', '>=', $validated['from'].' 00:00:00');
        }

        if (isset($validated['to'])) {
            $query->where('starts_at', '<=', $validated['to'].' 23:59:59');
        }

        if (isset($validated['q']) && trim($validated['q']) !== '') {
            $term = '%'.addcslashes(trim($validated['q']), '%_\\').'%';
            $query->where(function (Builder $query) use ($term): void {
                $query->where('title', 'like', $term)
                    ->orWhere('venue_name', 'like', $term)
                    ->orWhere('city', 'like', $term)
                    ->orWhere('organizer_name', 'like', $term)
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
            'newest' => $query->orderByDesc('id'),
            'featured' => $query->orderByDesc('is_featured')->orderBy('starts_at'),
            default => $query->orderBy('starts_at')->orderBy('id'),
        };

        $events = $query->limit($limit)->get();

        return response()->json([
            'data' => $events
                ->map(fn (BookingEvent $event) => (new BookingEventResource($event))->resolve($request))
                ->all(),
            'meta' => [
                'next_before_id' => $events->count() === $limit ? $events->last()->id : null,
            ],
        ]);
    }

    public function show(Request $request, BookingEvent $event): JsonResponse
    {
        abort_unless($event->isPublished(), 404);

        $event->load(['ticketTypes' => fn (Relation $query) => $query
            ->where('is_active', true)
            ->orderBy('position')
            ->orderBy('id')]);

        return response()->json(
            (new BookingEventResource($event))->resolve($request),
        );
    }

    public function tickets(Request $request, BookingEvent $event, TicketSalesService $tickets): JsonResponse
    {
        abort_unless($event->isPublished(), 404);

        return response()->json([
            'data' => $tickets->availability($event),
            'meta' => [
                'event_id' => $event->id,
                'sales_open' => $event->salesOpen(),
                'has_ended' => $event->hasEnded(),
            ],
        ]);
    }

    public function quote(Request $request, BookingEvent $event, TicketSalesService $tickets): JsonResponse
    {
        abort_unless($event->isPublished(), 404);

        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:10'],
            'items.*.ticket_type_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
        ]);

        return response()->json(
            $tickets->preview($event, $validated['items']),
        );
    }
}
