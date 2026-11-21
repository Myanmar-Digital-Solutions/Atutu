<?php

namespace App\Modules\Bookings\Http\Controllers;

use App\Modules\Bookings\Http\Resources\BookingEventResource;
use App\Modules\Bookings\Http\Resources\BookingTicketOrderResource;
use App\Modules\Bookings\Http\Resources\BookingTicketResource;
use App\Modules\Bookings\Models\BookingEvent;
use App\Modules\Bookings\Models\BookingTicket;
use App\Modules\Bookings\Models\BookingTicketOrder;
use App\Modules\Bookings\Services\TicketSalesService;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TicketOrganizerController extends Controller
{
    public function events(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(BookingEvent::STATUSES)],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = (int) ($validated['limit'] ?? 20);
        $user = $request->user();

        $events = BookingEvent::query()
            ->with(['ticketTypes' => fn (Relation $query) => $query->orderBy('position')->orderBy('id')])
            ->withCount(['orders', 'tickets'])
            ->when(! $user->isAdmin(), fn (Builder $query) => $query->where('organizer_user_id', $user->id))
            ->when(isset($validated['status']), fn (Builder $query) => $query->where('status', $validated['status']))
            ->when(isset($validated['before_id']), fn (Builder $query) => $query->where('id', '<', (int) $validated['before_id']))
            ->latest('id')
            ->limit($limit)
            ->get();

        return response()->json([
            'data' => $events
                ->map(fn (BookingEvent $event) => (new BookingEventResource($event))->resolve($request) + [
                    'orders_count' => (int) $event->orders_count,
                    'tickets_count' => (int) $event->tickets_count,
                ])
                ->all(),
            'meta' => [
                'next_before_id' => $events->count() === $limit ? $events->last()->id : null,
            ],
        ]);
    }

    public function event(Request $request, BookingEvent $event): JsonResponse
    {
        $this->authorizeEvent($request->user(), $event);

        $event->load(['ticketTypes' => fn (Relation $query) => $query->orderBy('position')->orderBy('id')]);

        $paidOrders = $event->orders()->where('status', BookingTicketOrder::STATUS_PAID);

        return response()->json([
            'event' => (new BookingEventResource($event))->resolve($request),
            'stats' => [
                'orders' => (clone $paidOrders)->count(),
                'tickets_sold' => (int) $event->tickets()
                    ->whereIn('status', [BookingTicket::STATUS_VALID, BookingTicket::STATUS_USED])
                    ->count(),
                'checked_in' => (int) $event->tickets()
                    ->where('status', BookingTicket::STATUS_USED)
                    ->count(),
                'revenue' => (int) (clone $paidOrders)->sum('total'),
                'currency' => (string) $event->currency,
                'settled' => $event->settled_at !== null,
            ],
        ]);
    }

    public function orders(Request $request, BookingEvent $event): JsonResponse
    {
        $this->authorizeEvent($request->user(), $event);

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(BookingTicketOrder::STATUSES)],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = (int) ($validated['limit'] ?? 30);

        $orders = $event->orders()
            ->with(['user', 'tickets.ticketType'])
            ->when(isset($validated['status']), fn (Builder $query) => $query->where('status', $validated['status']))
            ->when(isset($validated['before_id']), fn (Builder $query) => $query->where('id', '<', (int) $validated['before_id']))
            ->latest('id')
            ->limit($limit)
            ->get();

        return response()->json([
            'data' => $orders
                ->map(fn (BookingTicketOrder $order) => (new BookingTicketOrderResource($order))->resolve($request) + [
                    'buyer' => $order->user === null ? null : [
                        'id' => $order->user->id,
                        'name' => $order->user->displayName(),
                    ],
                ])
                ->all(),
            'meta' => [
                'next_before_id' => $orders->count() === $limit ? $orders->last()->id : null,
            ],
        ]);
    }

    public function checkIn(Request $request, BookingEvent $event, TicketSalesService $tickets): JsonResponse
    {
        $this->authorizeEvent($request->user(), $event);

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:40'],
        ]);

        $ticket = $tickets->checkIn($event, $validated['code'], $request->user());

        return response()->json(
            (new BookingTicketResource($ticket->load(['event', 'ticketType'])))->resolve($request),
        );
    }

    public function refund(Request $request, BookingTicketOrder $order, TicketSalesService $tickets): JsonResponse
    {
        $event = $order->event;

        abort_unless($event !== null, 404);
        $this->authorizeEvent($request->user(), $event);

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:300'],
        ]);

        $refunded = $tickets->cancel($order, $request->user(), $validated['reason'] ?? null, true);

        return response()->json(
            (new BookingTicketOrderResource($refunded->load(['event', 'tickets.ticketType'])))->resolve($request),
        );
    }

    public function settle(Request $request, BookingEvent $event, TicketSalesService $tickets): JsonResponse
    {
        $this->authorizeEvent($request->user(), $event);

        if (! $event->hasEnded()) {
            abort(422, 'The event has not ended yet.');
        }

        $settled = $tickets->settleEvent($event);

        return response()->json([
            'settled_orders' => $settled,
            'event_id' => $event->id,
            'settled_at' => optional($event->fresh()->settled_at)->toIso8601String(),
        ]);
    }

    private function authorizeEvent(User $user, BookingEvent $event): void
    {
        abort_unless($user->isAdmin() || $event->isOrganizer($user), 403);
    }
}
