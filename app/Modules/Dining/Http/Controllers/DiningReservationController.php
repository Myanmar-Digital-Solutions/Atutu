<?php

namespace App\Modules\Dining\Http\Controllers;

use App\Modules\Dining\Http\Resources\DiningReservationResource;
use App\Modules\Dining\Models\DiningReservation;
use App\Modules\Dining\Models\DiningVenue;
use App\Modules\Dining\Services\DiningReservationService;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DiningReservationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(DiningReservation::STATUSES)],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = (int) ($validated['limit'] ?? 20);

        $reservations = $request->user()
            ->diningReservations()
            ->with(['venue', 'table'])
            ->when(isset($validated['status']), fn (Builder $query) => $query->where('status', $validated['status']))
            ->when(isset($validated['before_id']), fn (Builder $query) => $query->where('id', '<', (int) $validated['before_id']))
            ->latest('id')
            ->limit($limit)
            ->get();

        return response()->json([
            'data' => $reservations
                ->map(fn (DiningReservation $reservation) => (new DiningReservationResource($reservation))->resolve($request))
                ->all(),
            'meta' => [
                'next_before_id' => $reservations->count() === $limit ? $reservations->last()->id : null,
            ],
        ]);
    }

    public function providerIndex(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(DiningReservation::STATUSES)],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = (int) ($validated['limit'] ?? 20);
        $user = $request->user();

        $reservations = DiningReservation::query()
            ->with(['venue', 'table', 'guest'])
            ->when(! $user->isAdmin(), fn (Builder $query) => $query->where('provider_user_id', $user->id))
            ->when(isset($validated['status']), fn (Builder $query) => $query->where('status', $validated['status']))
            ->when(isset($validated['date']), fn (Builder $query) => $query->whereDate('reservation_date', $validated['date']))
            ->when(isset($validated['before_id']), fn (Builder $query) => $query->where('id', '<', (int) $validated['before_id']))
            ->latest('id')
            ->limit($limit)
            ->get();

        return response()->json([
            'data' => $reservations
                ->map(fn (DiningReservation $reservation) => (new DiningReservationResource($reservation))->resolve($request))
                ->all(),
            'meta' => [
                'next_before_id' => $reservations->count() === $limit ? $reservations->last()->id : null,
            ],
        ]);
    }

    public function store(Request $request, DiningVenue $venue, DiningReservationService $dining): JsonResponse
    {
        abort_unless($venue->isPublished(), 404);

        $validated = $request->validate([
            'reservation_date' => ['required', 'date_format:Y-m-d'],
            'reservation_time' => ['required', 'date_format:H:i'],
            'party_size' => ['required', 'integer', 'min:1', 'max:'.(int) config('atutu.dining.max_party', 12)],
            'guest_name' => ['nullable', 'string', 'max:120'],
            'guest_phone' => ['nullable', 'string', 'max:30'],
            'guest_email' => ['nullable', 'email', 'max:190'],
            'special_requests' => ['nullable', 'string', 'max:1000'],
        ]);

        $reservation = $dining->create($request->user(), $venue, $validated);

        return response()->json(
            (new DiningReservationResource($reservation))->resolve($request),
            201,
        );
    }

    public function show(Request $request, DiningReservation $reservation): JsonResponse
    {
        $this->authorizeView($request->user(), $reservation);

        $reservation->load(['venue', 'table']);

        return response()->json(
            (new DiningReservationResource($reservation))->resolve($request),
        );
    }

    public function cancel(Request $request, DiningReservation $reservation, DiningReservationService $dining): JsonResponse
    {
        $user = $request->user();
        $isAdmin = $user->isAdmin();

        abort_unless($reservation->isGuest($user) || $isAdmin, 403);

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:300'],
        ]);

        $cancelled = $dining->cancel($reservation, $user, $validated['reason'] ?? null, $isAdmin);

        return response()->json(
            (new DiningReservationResource($cancelled->load(['venue', 'table'])))->resolve($request),
        );
    }

    public function seat(Request $request, DiningReservation $reservation, DiningReservationService $dining): JsonResponse
    {
        $this->authorizeProvider($request->user(), $reservation);

        $seated = $dining->seat($reservation, $request->user());

        return response()->json(
            (new DiningReservationResource($seated->load(['venue', 'table'])))->resolve($request),
        );
    }

    public function complete(Request $request, DiningReservation $reservation, DiningReservationService $dining): JsonResponse
    {
        $this->authorizeProvider($request->user(), $reservation);

        $completed = $dining->complete($reservation, $request->user());

        return response()->json(
            (new DiningReservationResource($completed->load(['venue', 'table'])))->resolve($request),
        );
    }

    private function authorizeView(User $user, DiningReservation $reservation): void
    {
        abort_unless(
            $reservation->isGuest($user) || $reservation->isProvider($user) || $user->isAdmin(),
            404,
        );
    }

    private function authorizeProvider(User $user, DiningReservation $reservation): void
    {
        abort_unless($reservation->isProvider($user) || $user->isAdmin(), 403);
    }
}
