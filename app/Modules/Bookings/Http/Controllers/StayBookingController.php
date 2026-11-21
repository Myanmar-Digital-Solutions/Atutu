<?php

namespace App\Modules\Bookings\Http\Controllers;

use App\Modules\Bookings\Http\Resources\BookingStayResource;
use App\Modules\Bookings\Http\Resources\BookingStayReviewResource;
use App\Modules\Bookings\Models\BookingProperty;
use App\Modules\Bookings\Models\BookingRoomType;
use App\Modules\Bookings\Models\BookingStay;
use App\Modules\Bookings\Services\StayBookingService;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class StayBookingController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(BookingStay::STATUSES)],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = (int) ($validated['limit'] ?? 20);

        $stays = $request->user()
            ->bookings()
            ->with(['property', 'roomType', 'review'])
            ->when(isset($validated['status']), fn (Builder $query) => $query->where('status', $validated['status']))
            ->when(isset($validated['before_id']), fn (Builder $query) => $query->where('id', '<', (int) $validated['before_id']))
            ->latest('id')
            ->limit($limit)
            ->get();

        return response()->json([
            'data' => $stays
                ->map(fn (BookingStay $stay) => (new BookingStayResource($stay))->resolve($request))
                ->all(),
            'meta' => [
                'next_before_id' => $stays->count() === $limit ? $stays->last()->id : null,
            ],
        ]);
    }

    public function providerIndex(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(BookingStay::STATUSES)],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = (int) ($validated['limit'] ?? 20);
        $user = $request->user();

        $stays = BookingStay::query()
            ->with(['property', 'roomType', 'review', 'guest'])
            ->when(! $user->isAdmin(), fn (Builder $query) => $query->where('provider_user_id', $user->id))
            ->when(isset($validated['status']), fn (Builder $query) => $query->where('status', $validated['status']))
            ->when(isset($validated['before_id']), fn (Builder $query) => $query->where('id', '<', (int) $validated['before_id']))
            ->latest('id')
            ->limit($limit)
            ->get();

        return response()->json([
            'data' => $stays
                ->map(fn (BookingStay $stay) => (new BookingStayResource($stay))->resolve($request))
                ->all(),
            'meta' => [
                'next_before_id' => $stays->count() === $limit ? $stays->last()->id : null,
            ],
        ]);
    }

    public function store(Request $request, BookingProperty $property, StayBookingService $stays): JsonResponse
    {
        abort_unless($property->isPublished(), 404);

        $validated = $request->validate([
            'room_type_id' => ['required', 'integer'],
            'check_in' => ['required', 'date_format:Y-m-d'],
            'check_out' => ['required', 'date_format:Y-m-d', 'after:check_in'],
            'rooms' => ['nullable', 'integer', 'min:1'],
            'guests' => ['nullable', 'integer', 'min:1'],
            'guest_name' => ['nullable', 'string', 'max:120'],
            'guest_phone' => ['nullable', 'string', 'max:30'],
            'guest_email' => ['nullable', 'email', 'max:190'],
            'special_requests' => ['nullable', 'string', 'max:1000'],
        ]);

        /** @var BookingRoomType $roomType */
        $roomType = $property->roomTypes()->whereKey($validated['room_type_id'])->firstOrFail();

        $stay = $stays->create($request->user(), $property, $roomType, $validated);

        return response()->json(
            (new BookingStayResource($stay))->resolve($request),
            201,
        );
    }

    public function show(Request $request, BookingStay $stay): JsonResponse
    {
        $this->authorizeView($request->user(), $stay);

        $stay->load(['property', 'roomType', 'review.user']);

        return response()->json(
            (new BookingStayResource($stay))->resolve($request),
        );
    }

    public function cancel(Request $request, BookingStay $stay, StayBookingService $stays): JsonResponse
    {
        $user = $request->user();
        $isAdmin = $user->isAdmin();
        $isGuest = $stay->isGuest($user);

        abort_unless($isGuest || $isAdmin, 403);

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:300'],
        ]);

        $cancelled = $stays->cancel($stay, $user, $validated['reason'] ?? null, $isAdmin);

        return response()->json(
            (new BookingStayResource($cancelled->load(['property', 'roomType'])))->resolve($request),
        );
    }

    public function review(Request $request, BookingStay $stay, StayBookingService $stays): JsonResponse
    {
        $validated = $request->validate([
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'cleanliness' => ['nullable', 'integer', 'min:1', 'max:5'],
            'location' => ['nullable', 'integer', 'min:1', 'max:5'],
            'service' => ['nullable', 'integer', 'min:1', 'max:5'],
            'value' => ['nullable', 'integer', 'min:1', 'max:5'],
            'comment' => ['nullable', 'string', 'max:2000'],
        ]);

        $review = $stays->review($stay, $request->user(), $validated);

        return response()->json(
            (new BookingStayReviewResource($review->load('user')))->resolve($request),
            201,
        );
    }

    public function checkIn(Request $request, BookingStay $stay, StayBookingService $stays): JsonResponse
    {
        $this->authorizeProvider($request->user(), $stay);

        $checked = $stays->checkIn($stay, $request->user());

        return response()->json(
            (new BookingStayResource($checked->load(['property', 'roomType'])))->resolve($request),
        );
    }

    public function checkOut(Request $request, BookingStay $stay, StayBookingService $stays): JsonResponse
    {
        $this->authorizeProvider($request->user(), $stay);

        $checked = $stays->checkOut($stay, $request->user());
        $stays->settle($checked);

        return response()->json(
            (new BookingStayResource($checked->fresh()->load(['property', 'roomType'])))->resolve($request),
        );
    }

    private function authorizeView(User $user, BookingStay $stay): void
    {
        abort_unless(
            $stay->isGuest($user) || $stay->isProvider($user) || $user->isAdmin(),
            404,
        );
    }

    private function authorizeProvider(User $user, BookingStay $stay): void
    {
        abort_unless($stay->isProvider($user) || $user->isAdmin(), 403);
    }
}
