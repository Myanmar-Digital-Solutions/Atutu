<?php

namespace App\Modules\Cinema\Http\Controllers;

use App\Modules\Cinema\Http\Resources\CinemaOrderResource;
use App\Modules\Cinema\Http\Resources\CinemaShowtimeResource;
use App\Modules\Cinema\Http\Resources\CinemaTicketResource;
use App\Modules\Cinema\Models\CinemaOrder;
use App\Modules\Cinema\Models\CinemaShowtime;
use App\Modules\Cinema\Models\CinemaTicket;
use App\Modules\Cinema\Services\CinemaTicketingService;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CinemaOrderController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in([CinemaOrder::STATUS_PAID, CinemaOrder::STATUS_CANCELLED, CinemaOrder::STATUS_REFUNDED])],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = (int) ($validated['limit'] ?? 20);

        $orders = $request->user()
            ->cinemaOrders()
            ->with(['showtime.movie', 'showtime.venue', 'tickets'])
            ->when(isset($validated['status']), fn (Builder $query) => $query->where('status', $validated['status']))
            ->when(isset($validated['before_id']), fn (Builder $query) => $query->where('id', '<', (int) $validated['before_id']))
            ->latest('id')
            ->limit($limit)
            ->get();

        return response()->json([
            'data' => $orders
                ->map(fn (CinemaOrder $order) => (new CinemaOrderResource($order))->resolve($request))
                ->all(),
            'meta' => [
                'next_before_id' => $orders->count() === $limit ? $orders->last()->id : null,
            ],
        ]);
    }

    public function store(Request $request, CinemaShowtime $showtime, CinemaTicketingService $cinema): JsonResponse
    {
        $validated = $request->validate([
            'quantity' => ['required', 'integer', 'min:1', 'max:'.(int) config('atutu.cinema.max_per_order', 8)],
            'seats' => ['nullable', 'array', 'max:'.(int) config('atutu.cinema.max_per_order', 8)],
            'seats.*' => ['string', 'max:20'],
            'attendees' => ['nullable', 'array', 'max:'.(int) config('atutu.cinema.max_per_order', 8)],
            'attendees.*.name' => ['nullable', 'string', 'max:120'],
            'attendees.*.email' => ['nullable', 'email', 'max:190'],
            'attendees.*.seat' => ['nullable', 'string', 'max:40'],
            'attendee_name' => ['nullable', 'string', 'max:120'],
            'attendee_email' => ['nullable', 'email', 'max:190'],
        ]);

        $order = $cinema->purchase($request->user(), $showtime, $validated);

        return response()->json(
            (new CinemaOrderResource($order))->resolve($request),
            201,
        );
    }

    public function show(Request $request, CinemaOrder $order): JsonResponse
    {
        $user = $request->user();

        abort_unless($order->isBuyer($user) || $user->isAdmin(), 404);

        $order->load(['showtime.movie', 'showtime.venue', 'tickets']);

        return response()->json(
            (new CinemaOrderResource($order))->resolve($request),
        );
    }

    public function cancel(Request $request, CinemaOrder $order, CinemaTicketingService $cinema): JsonResponse
    {
        $user = $request->user();
        $isAdmin = $user->isAdmin();

        abort_unless($order->isBuyer($user) || $isAdmin, 403);

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:300'],
        ]);

        $cancelled = $cinema->cancel($order, $user, $validated['reason'] ?? null, $isAdmin);

        return response()->json(
            (new CinemaOrderResource($cancelled->load(['showtime.movie', 'showtime.venue', 'tickets'])))->resolve($request),
        );
    }

    public function tickets(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in([CinemaTicket::STATUS_VALID, CinemaTicket::STATUS_USED, CinemaTicket::STATUS_REFUNDED])],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = (int) ($validated['limit'] ?? 20);

        $tickets = $request->user()
            ->cinemaTickets()
            ->with(['showtime.movie', 'showtime.venue'])
            ->when(isset($validated['status']), fn (Builder $query) => $query->where('status', $validated['status']))
            ->when(isset($validated['before_id']), fn (Builder $query) => $query->where('id', '<', (int) $validated['before_id']))
            ->latest('id')
            ->limit($limit)
            ->get();

        return response()->json([
            'data' => $tickets
                ->map(fn (CinemaTicket $ticket) => (new CinemaTicketResource($ticket))->resolve($request))
                ->all(),
            'meta' => [
                'next_before_id' => $tickets->count() === $limit ? $tickets->last()->id : null,
            ],
        ]);
    }

    public function showTicket(Request $request, string $code): JsonResponse
    {
        $user = $request->user();

        /** @var CinemaTicket|null $ticket */
        $ticket = CinemaTicket::query()
            ->where('code', strtoupper(trim($code)))
            ->with(['showtime.movie', 'showtime.venue', 'user'])
            ->first();

        abort_if($ticket === null, 404);

        abort_unless((int) $ticket->user_id === (int) $user->id || $user->isAdmin(), 404);

        return response()->json(
            (new CinemaTicketResource($ticket))->resolve($request),
        );
    }

    public function providerShowtimes(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(CinemaShowtime::STATUSES)],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $user = $request->user();
        $limit = (int) ($validated['limit'] ?? 20);

        $showtimes = CinemaShowtime::query()
            ->with(['movie', 'venue'])
            ->withCount(['orders' => fn (Builder $query) => $query->where('status', CinemaOrder::STATUS_PAID)])
            ->when(! $user->isAdmin(), fn (Builder $query) => $query->whereHas('venue', fn (Builder $query) => $query
                ->where('provider_user_id', $user->id)))
            ->when(isset($validated['status']), fn (Builder $query) => $query->where('status', $validated['status']))
            ->when(isset($validated['date']), fn (Builder $query) => $query->whereDate('starts_at', $validated['date']))
            ->when(isset($validated['before_id']), fn (Builder $query) => $query->where('id', '<', (int) $validated['before_id']))
            ->orderByDesc('starts_at')
            ->limit($limit)
            ->get();

        return response()->json([
            'data' => $showtimes
                ->map(fn (CinemaShowtime $showtime) => (new CinemaShowtimeResource($showtime))->resolve($request)),
            'meta' => [
                'next_before_id' => $showtimes->count() === $limit ? $showtimes->last()->id : null,
            ],
        ]);
    }

    public function providerOrders(Request $request, CinemaShowtime $showtime): JsonResponse
    {
        $this->authorizeProvider($request->user(), $showtime);

        $orders = $showtime->orders()
            ->with(['tickets', 'buyer'])
            ->latest('id')
            ->limit(100)
            ->get();

        return response()->json([
            'data' => $orders
                ->map(fn (CinemaOrder $order) => (new CinemaOrderResource($order))->resolve($request))
                ->all(),
        ]);
    }

    public function checkIn(Request $request, CinemaShowtime $showtime, CinemaTicketingService $cinema): JsonResponse
    {
        $this->authorizeProvider($request->user(), $showtime);

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:40'],
        ]);

        $ticket = $cinema->checkIn($showtime, $validated['code'], $request->user());

        return response()->json(
            (new CinemaTicketResource($ticket->load(['showtime.movie', 'showtime.venue'])))->resolve($request),
        );
    }

    public function settle(Request $request, CinemaShowtime $showtime, CinemaTicketingService $cinema): JsonResponse
    {
        $this->authorizeProvider($request->user(), $showtime);

        if (! $showtime->hasEnded()) {
            throw ValidationException::withMessages([
                'showtime' => ['Payouts can be settled after the showtime ends.'],
            ]);
        }

        $count = $cinema->settleShowtime($showtime);

        return response()->json([
            'data' => [
                'showtime_id' => $showtime->id,
                'orders_settled' => $count,
                'settled_at' => optional($showtime->fresh()->settled_at)->toIso8601String(),
            ],
        ]);
    }

    private function authorizeProvider(User $user, CinemaShowtime $showtime): void
    {
        $showtime->loadMissing('venue');

        abort_unless($showtime->isProvider($user) || $user->isAdmin(), 403);
    }
}
