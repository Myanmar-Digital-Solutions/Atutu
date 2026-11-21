<?php

namespace App\Modules\Cinema\Http\Controllers;

use App\Modules\Cinema\Http\Resources\CinemaOrderResource;
use App\Modules\Cinema\Http\Resources\CinemaShowtimeResource;
use App\Modules\Cinema\Http\Resources\CinemaVenueResource;
use App\Modules\Cinema\Models\CinemaMovie;
use App\Modules\Cinema\Models\CinemaOrder;
use App\Modules\Cinema\Models\CinemaShowtime;
use App\Modules\Cinema\Models\CinemaVenue;
use App\Modules\Cinema\Services\CinemaTicketingService;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CinemaProviderController extends Controller
{
    public function dashboard(Request $request): JsonResponse
    {
        $user = $request->user();

        $venueQuery = CinemaVenue::query()
            ->when(! $user->isAdmin(), fn (Builder $query) => $query->where('provider_user_id', $user->id));

        $venues = (clone $venueQuery)->withCount('showtimes')->orderBy('name')->get();
        $venueIds = $venues->pluck('id')->all();

        $showtimeQuery = CinemaShowtime::query()->whereIn('cinema_venue_id', $venueIds);

        $upcomingQuery = (clone $showtimeQuery)
            ->where('status', CinemaShowtime::STATUS_SCHEDULED)
            ->where('starts_at', '>=', now());

        $orderQuery = CinemaOrder::query()
            ->where('status', CinemaOrder::STATUS_PAID)
            ->whereHas('showtime', fn (Builder $query) => $query->whereIn('cinema_venue_id', $venueIds));

        $settledQuery = (clone $orderQuery)->whereNotNull('settled_at');

        $stats = [
            'venues' => count($venueIds),
            'upcoming_showtimes' => (clone $upcomingQuery)->count(),
            'tickets_sold' => (int) (clone $upcomingQuery)->sum('seats_sold'),
            'orders' => (clone $orderQuery)->count(),
            'gross_revenue' => (int) (clone $orderQuery)->sum('total'),
            'settled_revenue' => (int) (clone $settledQuery)->sum('total'),
            'pending_settlement' => (clone $orderQuery)->whereNull('settled_at')->count(),
            'currency' => (string) config('atutu.cinema.currency', 'MMK'),
        ];

        $showtimes = (clone $showtimeQuery)
            ->with(['movie', 'venue'])
            ->withCount(['orders' => fn (Builder $query) => $query->where('status', CinemaOrder::STATUS_PAID)])
            ->where('starts_at', '>=', now()->subDay())
            ->orderBy('starts_at')
            ->limit(25)
            ->get();

        $orders = (clone $orderQuery)
            ->with(['showtime.movie', 'showtime.venue', 'tickets', 'buyer'])
            ->latest('id')
            ->limit(10)
            ->get();

        return response()->json([
            'data' => [
                'stats' => $stats,
                'venues' => $venues
                    ->map(fn (CinemaVenue $venue) => (new CinemaVenueResource($venue))->resolve($request))
                    ->all(),
                'upcoming_showtimes' => $showtimes
                    ->map(fn (CinemaShowtime $showtime) => (new CinemaShowtimeResource($showtime))->resolve($request))
                    ->all(),
                'recent_orders' => $orders
                    ->map(fn (CinemaOrder $order) => (new CinemaOrderResource($order))->resolve($request))
                    ->all(),
            ],
        ]);
    }

    public function storeShowtime(Request $request, CinemaTicketingService $cinema): JsonResponse
    {
        $validated = $this->validateSchedule($request);
        $venue = CinemaVenue::query()->findOrFail((int) $validated['cinema_venue_id']);

        $this->authorizeVenue($request->user(), $venue);

        $movie = CinemaMovie::query()->findOrFail((int) $validated['cinema_movie_id']);
        abort_unless($movie->isPublished(), 422, 'Only published movies can be scheduled.');

        $showtime = $cinema->createShowtime($validated, $request->user());

        return response()->json(
            (new CinemaShowtimeResource($showtime->load(['movie', 'venue'])))->resolve($request),
            201,
        );
    }

    public function reschedule(Request $request, CinemaShowtime $showtime, CinemaTicketingService $cinema): JsonResponse
    {
        $this->authorizeShowtime($request->user(), $showtime);

        $validated = $request->validate([
            'starts_at' => ['nullable', 'date', 'after:now'],
            'ends_at' => ['nullable', 'date'],
            'screen_name' => ['nullable', 'string', 'max:80'],
            'base_price' => ['nullable', 'integer', 'min:0', 'max:100000000'],
        ]);

        $updated = $cinema->rescheduleShowtime($showtime, $validated, $request->user());

        return response()->json(
            (new CinemaShowtimeResource($updated->load(['movie', 'venue'])))->resolve($request),
        );
    }

    public function cancel(Request $request, CinemaShowtime $showtime, CinemaTicketingService $cinema): JsonResponse
    {
        $this->authorizeShowtime($request->user(), $showtime);

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:300'],
        ]);

        $result = $cinema->cancelShowtime($showtime, $request->user(), $validated['reason'] ?? null);

        return response()->json([
            'data' => [
                'showtime_id' => (int) $showtime->id,
                'status' => CinemaShowtime::STATUS_CANCELLED,
                ...$result,
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateSchedule(Request $request): array
    {
        return $request->validate([
            'cinema_venue_id' => ['required', 'integer', 'exists:cinema_venues,id'],
            'cinema_movie_id' => ['required', 'integer', 'exists:cinema_movies,id'],
            'screen_name' => ['required', 'string', 'max:80'],
            'starts_at' => ['required', 'date', 'after:now'],
            'ends_at' => ['nullable', 'date'],
            'base_price' => ['required', 'integer', 'min:0', 'max:100000000'],
            'total_seats' => ['nullable', 'integer', 'min:1', 'max:2000'],
            'seat_rows' => ['nullable', 'integer', 'min:1', 'max:52'],
            'seats_per_row' => ['nullable', 'integer', 'min:1', 'max:60'],
            'aisle_after' => ['nullable', 'integer', 'min:0', 'max:60'],
            'sales_start_at' => ['nullable', 'date'],
            'sales_end_at' => ['nullable', 'date'],
        ]);
    }

    private function authorizeVenue(User $user, CinemaVenue $venue): void
    {
        abort_unless(
            $user->isAdmin() || ((int) $venue->provider_user_id === (int) $user->id),
            403,
        );
    }

    private function authorizeShowtime(User $user, CinemaShowtime $showtime): void
    {
        $showtime->loadMissing('venue');

        abort_unless(
            $user->isAdmin()
                || ($showtime->venue !== null && (int) $showtime->venue->provider_user_id === (int) $user->id),
            403,
        );
    }
}
