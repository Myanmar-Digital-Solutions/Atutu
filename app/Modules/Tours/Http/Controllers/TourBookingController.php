<?php

namespace App\Modules\Tours\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Tours\Http\Resources\TourBookingResource;
use App\Modules\Tours\Models\Tour;
use App\Modules\Tours\Models\TourBooking;
use App\Modules\Tours\Models\TourDeparture;
use App\Modules\Tours\Services\TourBookingService;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TourBookingController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(TourBooking::STATUSES)],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = (int) ($validated['limit'] ?? 20);

        $bookings = $request->user()
            ->tourBookings()
            ->with(['tour', 'departure'])
            ->when(isset($validated['status']), fn (Builder $query) => $query->where('status', $validated['status']))
            ->when(isset($validated['before_id']), fn (Builder $query) => $query->where('id', '<', (int) $validated['before_id']))
            ->latest('id')
            ->limit($limit)
            ->get();

        return response()->json([
            'data' => $bookings
                ->map(fn (TourBooking $booking) => (new TourBookingResource($booking))->resolve($request))
                ->all(),
            'meta' => [
                'next_before_id' => $bookings->count() === $limit ? $bookings->last()->id : null,
            ],
        ]);
    }

    public function providerIndex(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(TourBooking::STATUSES)],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = (int) ($validated['limit'] ?? 20);
        $user = $request->user();

        $bookings = TourBooking::query()
            ->with(['tour', 'departure', 'guest'])
            ->when(! $user->isAdmin(), fn (Builder $query) => $query->where('provider_user_id', $user->id))
            ->when(isset($validated['status']), fn (Builder $query) => $query->where('status', $validated['status']))
            ->when(isset($validated['before_id']), fn (Builder $query) => $query->where('id', '<', (int) $validated['before_id']))
            ->latest('id')
            ->limit($limit)
            ->get();

        return response()->json([
            'data' => $bookings
                ->map(fn (TourBooking $booking) => (new TourBookingResource($booking))->resolve($request))
                ->all(),
            'meta' => [
                'next_before_id' => $bookings->count() === $limit ? $bookings->last()->id : null,
            ],
        ]);
    }

    public function store(Request $request, Tour $tour, TourBookingService $tours): JsonResponse
    {
        abort_unless($tour->isPublished(), 404);

        $validated = $request->validate([
            'departure_id' => ['required', 'integer'],
            'participants' => ['required', 'integer', 'min:1', 'max:'.(int) config('atutu.tours.max_per_order', 10)],
            'contact_name' => ['nullable', 'string', 'max:120'],
            'contact_phone' => ['nullable', 'string', 'max:30'],
            'contact_email' => ['nullable', 'email', 'max:190'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        /** @var TourDeparture $departure */
        $departure = $tour->departures()->whereKey($validated['departure_id'])->firstOrFail();

        $booking = $tours->create($request->user(), $tour, $departure, $validated);

        return response()->json(
            (new TourBookingResource($booking))->resolve($request),
            201,
        );
    }

    public function show(Request $request, TourBooking $booking): JsonResponse
    {
        $this->authorizeView($request->user(), $booking);

        $booking->load(['tour', 'departure']);

        return response()->json(
            (new TourBookingResource($booking))->resolve($request),
        );
    }

    public function cancel(Request $request, TourBooking $booking, TourBookingService $tours): JsonResponse
    {
        $user = $request->user();
        $isAdmin = $user->isAdmin();

        abort_unless($booking->isGuest($user) || $isAdmin, 403);

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:300'],
        ]);

        $cancelled = $tours->cancel($booking, $user, $validated['reason'] ?? null, $isAdmin);

        return response()->json(
            (new TourBookingResource($cancelled->load(['tour', 'departure'])))->resolve($request),
        );
    }

    public function complete(Request $request, TourBooking $booking, TourBookingService $tours): JsonResponse
    {
        $user = $request->user();

        abort_unless($booking->isProvider($user) || $user->isAdmin(), 403);

        $completed = $tours->complete($booking, $user);

        return response()->json(
            (new TourBookingResource($completed->load(['tour', 'departure'])))->resolve($request),
        );
    }

    private function authorizeView(User $user, TourBooking $booking): void
    {
        abort_unless(
            $booking->isGuest($user) || $booking->isProvider($user) || $user->isAdmin(),
            404,
        );
    }
}
