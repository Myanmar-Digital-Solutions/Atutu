<?php

namespace App\Modules\Bookings\Http\Controllers;

use App\Modules\Bookings\Http\Resources\BookingTicketOrderResource;
use App\Modules\Bookings\Http\Resources\BookingTicketResource;
use App\Modules\Bookings\Models\BookingEvent;
use App\Modules\Bookings\Models\BookingTicket;
use App\Modules\Bookings\Models\BookingTicketOrder;
use App\Modules\Bookings\Services\TicketSalesService;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TicketOrderController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(BookingTicketOrder::STATUSES)],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = (int) ($validated['limit'] ?? 20);

        $orders = $request->user()
            ->ticketOrders()
            ->with(['event', 'tickets.ticketType'])
            ->when(isset($validated['status']), fn (Builder $query) => $query->where('status', $validated['status']))
            ->when(isset($validated['before_id']), fn (Builder $query) => $query->where('id', '<', (int) $validated['before_id']))
            ->latest('id')
            ->limit($limit)
            ->get();

        return response()->json([
            'data' => $orders
                ->map(fn (BookingTicketOrder $order) => (new BookingTicketOrderResource($order))->resolve($request))
                ->all(),
            'meta' => [
                'next_before_id' => $orders->count() === $limit ? $orders->last()->id : null,
            ],
        ]);
    }

    public function store(Request $request, BookingEvent $event, TicketSalesService $tickets): JsonResponse
    {
        abort_unless($event->isPublished(), 404);

        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:10'],
            'items.*.ticket_type_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:50'],
            'items.*.attendees' => ['nullable', 'array', 'max:50'],
            'items.*.attendees.*.name' => ['nullable', 'string', 'max:120'],
            'items.*.attendees.*.email' => ['nullable', 'email', 'max:190'],
            'attendee_name' => ['nullable', 'string', 'max:120'],
            'attendee_email' => ['nullable', 'email', 'max:190'],
        ]);

        $order = $tickets->purchase($request->user(), $event, $validated);

        return response()->json(
            (new BookingTicketOrderResource($order))->resolve($request),
            201,
        );
    }

    public function show(Request $request, BookingTicketOrder $order): JsonResponse
    {
        $this->authorizeView($request->user(), $order);

        $order->load(['event', 'tickets.ticketType']);

        return response()->json(
            (new BookingTicketOrderResource($order))->resolve($request),
        );
    }

    public function cancel(Request $request, BookingTicketOrder $order, TicketSalesService $tickets): JsonResponse
    {
        $user = $request->user();
        $event = $order->event;
        $isOrganizer = $event !== null && $event->isOrganizer($user);
        $isAdmin = $user->isAdmin();

        abort_unless($order->isOwner($user) || $isOrganizer || $isAdmin, 403);

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:300'],
        ]);

        $cancelled = $tickets->cancel(
            $order,
            $user,
            $validated['reason'] ?? null,
            $isAdmin || $isOrganizer,
        );

        return response()->json(
            (new BookingTicketOrderResource($cancelled->load(['event', 'tickets.ticketType'])))->resolve($request),
        );
    }

    public function tickets(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(BookingTicket::STATUSES)],
            'event_id' => ['nullable', 'integer', 'min:1'],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $limit = (int) ($validated['limit'] ?? 30);

        $tickets = $request->user()
            ->tickets()
            ->with(['event', 'ticketType'])
            ->when(isset($validated['status']), fn (Builder $query) => $query->where('status', $validated['status']))
            ->when(isset($validated['event_id']), fn (Builder $query) => $query->where('booking_event_id', (int) $validated['event_id']))
            ->when(isset($validated['before_id']), fn (Builder $query) => $query->where('id', '<', (int) $validated['before_id']))
            ->latest('id')
            ->limit($limit)
            ->get();

        return response()->json([
            'data' => $tickets
                ->map(fn (BookingTicket $ticket) => (new BookingTicketResource($ticket))->resolve($request))
                ->all(),
            'meta' => [
                'next_before_id' => $tickets->count() === $limit ? $tickets->last()->id : null,
            ],
        ]);
    }

    public function showTicket(Request $request, string $code): JsonResponse
    {
        /** @var BookingTicket $ticket */
        $ticket = BookingTicket::query()
            ->where('code', strtoupper($code))
            ->firstOrFail();

        $user = $request->user();
        $event = $ticket->event;

        abort_unless(
            $ticket->isOwner($user) || $user->isAdmin() || ($event !== null && $event->isOrganizer($user)),
            404,
        );

        $ticket->load(['event', 'ticketType']);

        return response()->json(
            (new BookingTicketResource($ticket))->resolve($request),
        );
    }

    private function authorizeView(User $user, BookingTicketOrder $order): void
    {
        $event = $order->event;

        abort_unless(
            $order->isOwner($user)
                || $user->isAdmin()
                || ($event !== null && $event->isOrganizer($user)),
            404,
        );
    }
}
