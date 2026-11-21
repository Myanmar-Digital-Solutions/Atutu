<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Bookings\Models\BookingEvent;
use App\Modules\Bookings\Models\BookingInventory;
use App\Modules\Bookings\Models\BookingProperty;
use App\Modules\Bookings\Models\BookingRoomType;
use App\Modules\Bookings\Models\BookingStay;
use App\Modules\Bookings\Models\BookingTicket;
use App\Modules\Bookings\Models\BookingTicketOrder;
use App\Modules\Bookings\Models\BookingTicketType;
use App\Modules\Bookings\Services\StayBookingService;
use App\Modules\Bookings\Services\TicketSalesService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class AdminBookingController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(Request $request): View
    {
        $stats = [
            'properties' => BookingProperty::query()->count(),
            'published_properties' => BookingProperty::query()->published()->count(),
            'bookings' => BookingStay::query()->count(),
            'upcoming' => BookingStay::query()
                ->where('status', BookingStay::STATUS_CONFIRMED)
                ->whereDate('check_in', '>=', now()->toDateString())
                ->count(),
            'revenue' => (int) BookingStay::query()
                ->where('status', '!=', BookingStay::STATUS_CANCELLED)
                ->sum('total'),
            'refunded' => (int) BookingStay::query()->sum('refund_amount'),
            'events' => BookingEvent::query()->count(),
            'published_events' => BookingEvent::query()->published()->count(),
            'ticket_orders' => BookingTicketOrder::query()
                ->where('status', BookingTicketOrder::STATUS_PAID)
                ->count(),
            'tickets_sold' => BookingTicket::query()
                ->whereIn('status', [BookingTicket::STATUS_VALID, BookingTicket::STATUS_USED])
                ->count(),
            'ticket_revenue' => (int) BookingTicketOrder::query()
                ->where('status', BookingTicketOrder::STATUS_PAID)
                ->sum('total'),
        ];

        $series = $this->dailySeries($request, 'booking_stays', 'created_at', 'COUNT(*)', 14);

        $recentStays = BookingStay::query()
            ->with(['property', 'roomType', 'guest'])
            ->latest('id')
            ->limit(10)
            ->get();

        $upcomingEvents = BookingEvent::query()
            ->published()
            ->where('starts_at', '>=', now())
            ->orderBy('starts_at')
            ->limit(8)
            ->get();

        return view('admin.bookings.stays', compact('stats', 'series', 'recentStays', 'upcomingEvents'));
    }

    public function properties(Request $request): View
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', Rule::in(BookingProperty::STATUSES)],
            'sort' => ['nullable', Rule::in(['newest', 'name', 'rating'])],
        ]);

        $properties = BookingProperty::query()
            ->withCount(['roomTypes', 'stays'])
            ->when(isset($validated['q']) && trim($validated['q']) !== '', function (Builder $query) use ($validated): void {
                $term = '%'.addcslashes(trim($validated['q']), '%_\\').'%';
                $query->where(fn (Builder $query) => $query
                    ->where('name', 'like', $term)
                    ->orWhere('city', 'like', $term));
            })
            ->when(isset($validated['state']), fn (Builder $query) => $query->where('status', $validated['state']))
            ->when(($validated['sort'] ?? null) === 'name', fn (Builder $query) => $query->orderBy('name'))
            ->when(($validated['sort'] ?? null) === 'rating', fn (Builder $query) => $query->orderByDesc('rating_avg'))
            ->latest('id')
            ->limit(60)
            ->get();

        $stats = [
            'total' => BookingProperty::query()->count(),
            'published' => BookingProperty::query()->published()->count(),
            'draft' => BookingProperty::query()->where('status', BookingProperty::STATUS_DRAFT)->count(),
            'suspended' => BookingProperty::query()->where('status', BookingProperty::STATUS_SUSPENDED)->count(),
        ];

        return view('admin.bookings.properties', [
            'properties' => $properties,
            'stats' => $stats,
            'types' => BookingProperty::TYPES,
            'policies' => BookingProperty::POLICIES,
        ]);
    }

    public function storeProperty(Request $request): RedirectResponse
    {
        $validated = $this->validateProperty($request);

        $validated['slug'] = $this->uniqueSlug($validated['slug'] ?? $validated['name'], BookingProperty::class);
        $validated['published_at'] = $validated['status'] === BookingProperty::STATUS_PUBLISHED ? now() : null;

        $property = BookingProperty::query()->create($validated);

        return redirect()
            ->route('admin.stays.properties.show', $property)
            ->with('status', 'Property created. Add room types to start accepting bookings.');
    }

    public function showProperty(BookingProperty $property): View
    {
        $property->load([
            'roomTypes' => fn ($query) => $query->orderBy('position')->orderBy('id'),
            'reviews' => fn ($query) => $query->with('user')->latest('id')->limit(20),
        ])->loadCount('stays');

        return view('admin.bookings.property', [
            'property' => $property,
            'types' => BookingProperty::TYPES,
            'policies' => BookingProperty::POLICIES,
        ]);
    }

    public function updateProperty(Request $request, BookingProperty $property): RedirectResponse
    {
        $validated = $this->validateProperty($request);
        $validated['slug'] = isset($validated['slug']) && trim($validated['slug']) !== ''
            ? $this->uniqueSlug($validated['slug'], BookingProperty::class, $property->id)
            : $property->slug;

        if ($validated['status'] === BookingProperty::STATUS_PUBLISHED && $property->published_at === null) {
            $validated['published_at'] = now();
        }

        $property->update($validated);

        return redirect()->route('admin.stays.properties.show', $property)->with('status', 'Property updated.');
    }

    public function propertyStatus(Request $request, BookingProperty $property): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(BookingProperty::STATUSES)],
        ]);

        $property->forceFill([
            'status' => $validated['status'],
            'published_at' => $validated['status'] === BookingProperty::STATUS_PUBLISHED
                ? ($property->published_at ?? now())
                : $property->published_at,
        ])->save();

        return redirect()->back()->with('status', 'Property status updated.');
    }

    public function storeRoomType(Request $request, BookingProperty $property): RedirectResponse
    {
        $validated = $this->validateRoomType($request);

        $property->roomTypes()->create($validated);
        $this->syncMinPrice($property);

        return redirect()->route('admin.stays.properties.show', $property)->with('status', 'Room type added.');
    }

    public function updateRoomType(Request $request, BookingProperty $property, BookingRoomType $roomType): RedirectResponse
    {
        abort_unless((int) $roomType->booking_property_id === (int) $property->id, 404);

        $roomType->update($this->validateRoomType($request));
        $this->syncMinPrice($property);

        return redirect()->route('admin.stays.properties.show', $property)->with('status', 'Room type updated.');
    }

    public function destroyRoomType(BookingProperty $property, BookingRoomType $roomType): RedirectResponse
    {
        abort_unless((int) $roomType->booking_property_id === (int) $property->id, 404);

        $roomType->delete();
        $this->syncMinPrice($property);

        return redirect()->route('admin.stays.properties.show', $property)->with('status', 'Room type removed.');
    }

    public function inventory(Request $request, BookingRoomType $roomType): View
    {
        $roomType->load('property');

        $start = Carbon::parse((string) $request->query('from', now()->toDateString()))->startOfDay();
        $end = Carbon::parse((string) $request->query('to', now()->addDays(29)->toDateString()))->startOfDay();

        if ($end->lt($start)) {
            [$start, $end] = [$end, $start];
        }

        if ($start->diffInDays($end) > 60) {
            $end = $start->copy()->addDays(60);
        }

        $inventory = BookingInventory::query()
            ->where('booking_room_type_id', $roomType->id)
            ->whereBetween('date', [$start->toDateString(), $end->toDateString()])
            ->get()
            ->keyBy(fn (BookingInventory $row): string => $row->date->toDateString());

        $days = [];
        for ($date = $start->copy(); $date->lte($end); $date->addDay()) {
            $row = $inventory->get($date->toDateString());
            $days[] = [
                'date' => $date->toDateString(),
                'total_units' => (int) ($row?->total_units ?? $roomType->total_units),
                'booked_units' => (int) ($row?->booked_units ?? 0),
                'price' => $row?->price !== null ? (int) $row->price : null,
                'is_closed' => (bool) ($row?->is_closed ?? false),
            ];
        }

        return view('admin.bookings.inventory', [
            'roomType' => $roomType,
            'days' => $days,
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
        ]);
    }

    public function updateInventory(Request $request, BookingRoomType $roomType): RedirectResponse
    {
        $validated = $request->validate([
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'total_units' => ['required', 'integer', 'min:0', 'max:1000'],
            'price' => ['nullable', 'integer', 'min:0'],
            'is_closed' => ['nullable', 'boolean'],
        ]);

        $start = Carbon::parse($validated['start_date'])->startOfDay();
        $end = Carbon::parse($validated['end_date'])->startOfDay();

        abort_if($start->diffInDays($end) > 62, 422, 'Inventory windows are limited to 62 days.');

        for ($date = $start->copy(); $date->lte($end); $date->addDay()) {
            BookingInventory::query()->updateOrCreate(
                [
                    'booking_room_type_id' => $roomType->id,
                    'date' => $date->toDateString(),
                ],
                [
                    'total_units' => (int) $validated['total_units'],
                    'price' => ($validated['price'] ?? null) !== null ? (int) $validated['price'] : null,
                    'is_closed' => (bool) ($validated['is_closed'] ?? false),
                ],
            );
        }

        return redirect()
            ->route('admin.stays.room-types.inventory', [
                'room_type' => $roomType,
                'from' => $validated['start_date'],
                'to' => $validated['end_date'],
            ])
            ->with('status', 'Inventory updated for the selected dates.');
    }

    public function stays(Request $request): View
    {
        [$from, $to] = $this->dateRange($request);

        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(BookingStay::STATUSES)],
            'property_id' => ['nullable', 'integer', 'min:1'],
            'sort' => ['nullable', Rule::in(['newest', 'check_in', 'total'])],
        ]);

        $stays = BookingStay::query()
            ->with(['property', 'roomType', 'guest'])
            ->when(isset($validated['q']) && trim($validated['q']) !== '', function (Builder $query) use ($validated): void {
                $term = '%'.addcslashes(trim($validated['q']), '%_\\').'%';
                $query->where(fn (Builder $query) => $query
                    ->where('reference', 'like', $term)
                    ->orWhere('guest_name', 'like', $term));
            })
            ->when(isset($validated['status']), fn (Builder $query) => $query->where('status', $validated['status']))
            ->when(isset($validated['property_id']), fn (Builder $query) => $query->where('booking_property_id', (int) $validated['property_id']))
            ->when($from !== null, fn (Builder $query) => $query->where('check_in', '>=', $from->toDateString()))
            ->when($to !== null, fn (Builder $query) => $query->where('check_in', '<=', $to->toDateString()))
            ->when(($validated['sort'] ?? null) === 'check_in', fn (Builder $query) => $query->orderBy('check_in'))
            ->when(($validated['sort'] ?? null) === 'total', fn (Builder $query) => $query->orderByDesc('total'))
            ->latest('id')
            ->limit(60)
            ->get();

        return view('admin.bookings.stay-bookings', [
            'stays' => $stays,
            'properties' => BookingProperty::query()->orderBy('name')->limit(200)->get(['id', 'name']),
        ]);
    }

    public function showStay(BookingStay $stay): View
    {
        $stay->load(['property', 'roomType', 'guest', 'provider', 'review.user']);

        return view('admin.bookings.stay', ['stay' => $stay]);
    }

    public function cancelStay(Request $request, BookingStay $stay, StayBookingService $stays): RedirectResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:300'],
        ]);

        $stays->cancel($stay, $request->user(), $validated['reason'] ?? 'Cancelled by admin', true);

        return redirect()->route('admin.stays.bookings.show', $stay)->with('status', 'Stay cancelled and refunded.');
    }

    public function checkInStay(Request $request, BookingStay $stay, StayBookingService $stays): RedirectResponse
    {
        $stays->checkIn($stay, $request->user());

        return redirect()->route('admin.stays.bookings.show', $stay)->with('status', 'Guest checked in.');
    }

    public function checkOutStay(Request $request, BookingStay $stay, StayBookingService $stays): RedirectResponse
    {
        $stays->checkOut($stay, $request->user());
        $stays->settle($stay);

        return redirect()->route('admin.stays.bookings.show', $stay)->with('status', 'Guest checked out and payout settled.');
    }

    public function events(Request $request): View
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', Rule::in(BookingEvent::STATUSES)],
            'sort' => ['nullable', Rule::in(['soonest', 'newest'])],
        ]);

        $events = BookingEvent::query()
            ->withCount(['ticketTypes', 'orders', 'tickets'])
            ->when(isset($validated['q']) && trim($validated['q']) !== '', function (Builder $query) use ($validated): void {
                $term = '%'.addcslashes(trim($validated['q']), '%_\\').'%';
                $query->where(fn (Builder $query) => $query
                    ->where('title', 'like', $term)
                    ->orWhere('venue_name', 'like', $term)
                    ->orWhere('city', 'like', $term));
            })
            ->when(isset($validated['state']), fn (Builder $query) => $query->where('status', $validated['state']))
            ->when(($validated['sort'] ?? null) === 'soonest', fn (Builder $query) => $query->orderBy('starts_at'))
            ->latest('id')
            ->limit(60)
            ->get();

        $stats = [
            'total' => BookingEvent::query()->count(),
            'published' => BookingEvent::query()->published()->count(),
            'draft' => BookingEvent::query()->where('status', BookingEvent::STATUS_DRAFT)->count(),
            'ended' => BookingEvent::query()->where('status', BookingEvent::STATUS_ENDED)->count(),
        ];

        return view('admin.bookings.events', [
            'events' => $events,
            'stats' => $stats,
            'categories' => BookingEvent::CATEGORIES,
        ]);
    }

    public function storeEvent(Request $request): RedirectResponse
    {
        $validated = $this->validateEvent($request);
        $validated['slug'] = $this->uniqueSlug($validated['slug'] ?? $validated['title'], BookingEvent::class);

        $event = BookingEvent::query()->create($validated);

        return redirect()->route('admin.events.show', $event)->with('status', 'Event created. Add ticket types to open sales.');
    }

    public function showEvent(BookingEvent $event): View
    {
        $event->load([
            'ticketTypes' => fn ($query) => $query->orderBy('position')->orderBy('id'),
            'orders' => fn ($query) => $query->with(['user', 'tickets.ticketType'])->latest('id')->limit(30),
        ]);

        $stats = [
            'orders' => $event->orders()->where('status', BookingTicketOrder::STATUS_PAID)->count(),
            'tickets_sold' => (int) $event->tickets()
                ->whereIn('status', [BookingTicket::STATUS_VALID, BookingTicket::STATUS_USED])
                ->count(),
            'checked_in' => (int) $event->tickets()->where('status', BookingTicket::STATUS_USED)->count(),
            'revenue' => (int) $event->orders()->where('status', BookingTicketOrder::STATUS_PAID)->sum('total'),
        ];

        return view('admin.bookings.event', [
            'event' => $event,
            'stats' => $stats,
            'categories' => BookingEvent::CATEGORIES,
        ]);
    }

    public function updateEvent(Request $request, BookingEvent $event): RedirectResponse
    {
        $validated = $this->validateEvent($request);

        $validated['slug'] = isset($validated['slug']) && trim($validated['slug']) !== ''
            ? $this->uniqueSlug($validated['slug'], BookingEvent::class, $event->id)
            : $event->slug;

        $event->update($validated);

        return redirect()->route('admin.events.show', $event)->with('status', 'Event updated.');
    }

    public function eventStatus(Request $request, BookingEvent $event): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(BookingEvent::STATUSES)],
        ]);

        $event->forceFill(['status' => $validated['status']])->save();

        return redirect()->back()->with('status', 'Event status updated.');
    }

    public function storeTicketType(Request $request, BookingEvent $event): RedirectResponse
    {
        $event->ticketTypes()->create($this->validateTicketType($request));

        return redirect()->route('admin.events.show', $event)->with('status', 'Ticket type added.');
    }

    public function updateTicketType(Request $request, BookingEvent $event, BookingTicketType $ticketType): RedirectResponse
    {
        abort_unless((int) $ticketType->booking_event_id === (int) $event->id, 404);

        $ticketType->update($this->validateTicketType($request));

        return redirect()->route('admin.events.show', $event)->with('status', 'Ticket type updated.');
    }

    public function destroyTicketType(BookingEvent $event, BookingTicketType $ticketType): RedirectResponse
    {
        abort_unless((int) $ticketType->booking_event_id === (int) $event->id, 404);

        if ((int) $ticketType->quantity_sold > 0) {
            return redirect()->route('admin.events.show', $event)
                ->withErrors(['ticket_type' => 'Ticket types with sold tickets cannot be deleted.']);
        }

        $ticketType->delete();

        return redirect()->route('admin.events.show', $event)->with('status', 'Ticket type removed.');
    }

    public function checkInTicket(Request $request, BookingEvent $event, TicketSalesService $tickets): RedirectResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:40'],
        ]);

        $ticket = $tickets->checkIn($event, $validated['code'], $request->user());

        return redirect()->route('admin.events.show', $event)
            ->with('status', 'Ticket '.$ticket->code.' checked in for '.$ticket->attendee_name.'.');
    }

    public function settleEvent(Request $request, BookingEvent $event, TicketSalesService $tickets): RedirectResponse
    {
        if (! $event->hasEnded()) {
            return redirect()->route('admin.events.show', $event)
                ->withErrors(['event' => 'Only ended events can be settled.']);
        }

        $count = $tickets->settleEvent($event);

        return redirect()->route('admin.events.show', $event)
            ->with('status', $count.' ticket order(s) settled.');
    }

    public function ticketOrders(Request $request): View
    {
        [$from, $to] = $this->dateRange($request);

        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(BookingTicketOrder::STATUSES)],
            'event_id' => ['nullable', 'integer', 'min:1'],
            'sort' => ['nullable', Rule::in(['newest', 'total'])],
        ]);

        $orders = BookingTicketOrder::query()
            ->with(['event', 'user', 'tickets.ticketType'])
            ->when(isset($validated['q']) && trim($validated['q']) !== '', function (Builder $query) use ($validated): void {
                $term = '%'.addcslashes(trim($validated['q']), '%_\\').'%';
                $query->where(fn (Builder $query) => $query
                    ->where('reference', 'like', $term)
                    ->orWhereHas('user', fn (Builder $query) => $query->where('name', 'like', $term)));
            })
            ->when(isset($validated['status']), fn (Builder $query) => $query->where('status', $validated['status']))
            ->when(isset($validated['event_id']), fn (Builder $query) => $query->where('booking_event_id', (int) $validated['event_id']))
            ->when($from !== null, fn (Builder $query) => $query->where('created_at', '>=', $from))
            ->when($to !== null, fn (Builder $query) => $query->where('created_at', '<=', $to))
            ->when(($validated['sort'] ?? null) === 'total', fn (Builder $query) => $query->orderByDesc('total'))
            ->latest('id')
            ->limit(60)
            ->get();

        return view('admin.bookings.ticket-orders', [
            'orders' => $orders,
            'events' => BookingEvent::query()->orderByDesc('starts_at')->limit(200)->get(['id', 'title']),
        ]);
    }

    public function showTicketOrder(BookingTicketOrder $order): View
    {
        $order->load(['event', 'user', 'tickets.ticketType', 'cancelledBy']);

        return view('admin.bookings.ticket-order', ['order' => $order]);
    }

    public function refundTicketOrder(Request $request, BookingTicketOrder $order, TicketSalesService $tickets): RedirectResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:300'],
        ]);

        $tickets->cancel($order, $request->user(), $validated['reason'] ?? 'Refunded by admin', true);

        return redirect()->route('admin.events.orders.show', $order)->with('status', 'Ticket order refunded.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validateProperty(Request $request): array
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'slug' => ['nullable', 'string', 'max:140', 'alpha_dash'],
            'type' => ['required', Rule::in(BookingProperty::TYPES)],
            'description' => ['nullable', 'string', 'max:5000'],
            'address' => ['required', 'string', 'max:255'],
            'city' => ['required', 'string', 'max:120'],
            'area' => ['nullable', 'string', 'max:120'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'amenities' => ['nullable', 'string', 'max:2000'],
            'images' => ['nullable', 'string', 'max:5000'],
            'cover_image_url' => ['nullable', 'url', 'max:500'],
            'check_in_time' => ['required', 'string', 'max:5'],
            'check_out_time' => ['required', 'string', 'max:5'],
            'cancellation_policy' => ['required', Rule::in(BookingProperty::POLICIES)],
            'cancellation_free_hours' => ['nullable', 'integer', 'min:0', 'max:8760'],
            'cancellation_refund_bps' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'provider_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'status' => ['required', Rule::in(BookingProperty::STATUSES)],
            'is_featured' => ['nullable', 'boolean'],
        ]);

        $validated['amenities'] = $this->linesToArray($validated['amenities'] ?? null);
        $validated['images'] = $this->linesToArray($validated['images'] ?? null);
        $validated['is_featured'] = $request->boolean('is_featured');

        $terms = (array) config('atutu.bookings.cancellation.'.$validated['cancellation_policy'], []);
        $validated['cancellation_free_hours'] = $validated['cancellation_free_hours'] ?? (int) ($terms['free_hours'] ?? 24);
        $validated['cancellation_refund_bps'] = $validated['cancellation_refund_bps'] ?? (int) ($terms['refund_bps'] ?? 10000);

        return $validated;
    }

    /**
     * @return array<string, mixed>
     */
    private function validateRoomType(Request $request): array
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:3000'],
            'max_guests' => ['required', 'integer', 'min:1', 'max:50'],
            'beds' => ['required', 'integer', 'min:1', 'max:20'],
            'size_sqm' => ['nullable', 'integer', 'min:1', 'max:2000'],
            'base_price' => ['required', 'integer', 'min:0'],
            'total_units' => ['required', 'integer', 'min:1', 'max:1000'],
            'amenities' => ['nullable', 'string', 'max:2000'],
            'images' => ['nullable', 'string', 'max:5000'],
            'is_active' => ['nullable', 'boolean'],
            'position' => ['nullable', 'integer', 'min:0', 'max:1000'],
        ]);

        $validated['amenities'] = $this->linesToArray($validated['amenities'] ?? null);
        $validated['images'] = $this->linesToArray($validated['images'] ?? null);
        $validated['is_active'] = $request->boolean('is_active');
        $validated['position'] = $validated['position'] ?? 0;

        return $validated;
    }

    /**
     * @return array<string, mixed>
     */
    private function validateEvent(Request $request): array
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'slug' => ['nullable', 'string', 'max:160', 'alpha_dash'],
            'description' => ['nullable', 'string', 'max:8000'],
            'category' => ['required', Rule::in(BookingEvent::CATEGORIES)],
            'cover_image_url' => ['nullable', 'url', 'max:500'],
            'images' => ['nullable', 'string', 'max:5000'],
            'venue_name' => ['required', 'string', 'max:160'],
            'address' => ['nullable', 'string', 'max:255'],
            'city' => ['required', 'string', 'max:120'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'timezone' => ['required', 'string', 'max:64'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['nullable', 'date', 'after:starts_at'],
            'doors_open_at' => ['nullable', 'date'],
            'organizer_name' => ['required', 'string', 'max:160'],
            'organizer_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'status' => ['required', Rule::in(BookingEvent::STATUSES)],
            'sales_start_at' => ['nullable', 'date'],
            'sales_end_at' => ['nullable', 'date'],
            'currency' => ['required', 'string', 'size:3'],
            'is_featured' => ['nullable', 'boolean'],
            'age_limit' => ['nullable', 'integer', 'min:0', 'max:21'],
            'terms' => ['nullable', 'string', 'max:5000'],
        ]);

        $validated['images'] = $this->linesToArray($validated['images'] ?? null);
        $validated['is_featured'] = $request->boolean('is_featured');
        $validated['age_limit'] = $validated['age_limit'] ?? 0;

        return $validated;
    }

    /**
     * @return array<string, mixed>
     */
    private function validateTicketType(Request $request): array
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
            'price' => ['required', 'integer', 'min:0'],
            'quantity_total' => ['required', 'integer', 'min:1', 'max:1000000'],
            'min_per_order' => ['required', 'integer', 'min:1', 'max:50'],
            'max_per_order' => ['required', 'integer', 'min:1', 'max:50', 'gte:min_per_order'],
            'section' => ['nullable', 'string', 'max:80'],
            'sales_start_at' => ['nullable', 'date'],
            'sales_end_at' => ['nullable', 'date'],
            'is_active' => ['nullable', 'boolean'],
            'position' => ['nullable', 'integer', 'min:0', 'max:1000'],
        ]);

        $validated['is_active'] = $request->boolean('is_active');
        $validated['position'] = $validated['position'] ?? 0;

        return $validated;
    }

    /**
     * @return list<string>
     */
    private function linesToArray(?string $value): array
    {
        if ($value === null || trim($value) === '') {
            return [];
        }

        return collect(preg_split('/[\r\n,]+/', $value) ?: [])
            ->map(fn (string $line): string => trim($line))
            ->filter()
            ->values()
            ->all();
    }

    private function syncMinPrice(BookingProperty $property): void
    {
        $min = (int) $property->roomTypes()->where('is_active', true)->min('base_price');

        $property->forceFill(['min_price' => $min])->save();
    }

    private function uniqueSlug(string $value, string $model, ?int $ignoreId = null): string
    {
        $base = Str::slug($value) ?: Str::lower(Str::random(8));
        $slug = $base;
        $counter = 2;

        while ($model::query()
            ->where('slug', $slug)
            ->when($ignoreId !== null, fn (Builder $query) => $query->whereKeyNot($ignoreId))
            ->exists()) {
            $slug = $base.'-'.$counter++;
        }

        return $slug;
    }
}
