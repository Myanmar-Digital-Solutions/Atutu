<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Http\Controllers\Admin\Concerns\ManagesCatalogInputs;
use App\Modules\Cinema\Models\CinemaMovie;
use App\Modules\Cinema\Models\CinemaOrder;
use App\Modules\Cinema\Models\CinemaShowtime;
use App\Modules\Cinema\Models\CinemaTicket;
use App\Modules\Cinema\Models\CinemaVenue;
use App\Modules\Cinema\Models\CinemaWaitlistEntry;
use App\Modules\Cinema\Models\CinemaWatchlistEntry;
use App\Modules\Cinema\Services\CinemaTicketingService;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Wallet\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AdminCinemaController extends Controller
{
    use InteractsWithAdminPanel;
    use ManagesCatalogInputs;

    public function index(): View
    {
        return view('admin.cinema.index', [
            'stats' => $this->stats(),
            'recentOrders' => CinemaOrder::query()
                ->with(['showtime.movie', 'buyer'])
                ->latest('id')
                ->take(8)
                ->get(),
            'recentTickets' => CinemaTicket::query()
                ->with(['showtime.movie', 'showtime.venue'])
                ->latest('id')
                ->take(8)
                ->get(),
        ]);
    }

    public function venues(): View
    {
        return view('admin.cinema.venues', [
            'venues' => CinemaVenue::query()
                ->withCount(['showtimes', 'showtimes as upcoming_showtimes_count' => fn ($query) => $query->upcoming()])
                ->latest('id')
                ->paginate(100)
                ->withQueryString(),
            'statuses' => CinemaVenue::STATUSES,
        ]);
    }

    public function movies(): View
    {
        return view('admin.cinema.movies', [
            'movies' => CinemaMovie::query()
                ->withCount(['showtimes as upcoming_showtimes_count' => fn ($query) => $query->upcoming()])
                ->latest('id')
                ->paginate(100)
                ->withQueryString(),
            'ageRatings' => CinemaMovie::AGE_RATINGS,
        ]);
    }

    public function showtimes(Request $request): View
    {
        $filters = $request->validate([
            'venue_id' => ['nullable', 'integer', 'min:1'],
            'movie_id' => ['nullable', 'integer', 'min:1'],
            'showtime_status' => ['nullable', Rule::in(CinemaShowtime::STATUSES)],
        ]);

        $showtimes = CinemaShowtime::query()
            ->with(['movie', 'venue'])
            ->withCount(['orders' => fn (Builder $query) => $query->where('status', CinemaOrder::STATUS_PAID)])
            ->when(isset($filters['venue_id']), fn (Builder $query) => $query->where('cinema_venue_id', (int) $filters['venue_id']))
            ->when(isset($filters['movie_id']), fn (Builder $query) => $query->where('cinema_movie_id', (int) $filters['movie_id']))
            ->when(isset($filters['showtime_status']), fn (Builder $query) => $query->where('status', $filters['showtime_status']))
            ->orderByDesc('starts_at')
            ->paginate(100)
            ->withQueryString();

        return view('admin.cinema.showtimes', [
            'showtimes' => $showtimes,
            'filters' => $filters,
            'venues' => CinemaVenue::query()->orderBy('name')->limit(250)->get(),
            'movies' => CinemaMovie::query()->orderBy('title')->limit(250)->get(),
        ]);
    }

    public function sales(): View
    {
        return view('admin.cinema.sales', [
            'orders' => CinemaOrder::query()
                ->with(['showtime.movie', 'buyer', 'tickets'])
                ->latest('id')
                ->paginate(100, ['*'], 'orders_page')
                ->withQueryString(),
        ]);
    }

    public function tickets(): View
    {
        return view('admin.cinema.tickets', [
            'tickets' => CinemaTicket::query()
                ->with(['showtime.movie', 'showtime.venue'])
                ->latest('id')
                ->paginate(100, ['*'], 'tickets_page')
                ->withQueryString(),
            'waitlist' => CinemaWaitlistEntry::query()
                ->with(['showtime.movie', 'user'])
                ->open()
                ->latest('id')
                ->paginate(100, ['*'], 'waitlist_page')
                ->withQueryString(),
            'checkInShowtimes' => CinemaShowtime::query()
                ->with('movie')
                ->upcoming()
                ->where('status', CinemaShowtime::STATUS_SCHEDULED)
                ->orderBy('starts_at')
                ->limit(50)
                ->get(),
        ]);
    }

    public function storeVenue(Request $request): RedirectResponse
    {
        $validated = $this->validateVenue($request);

        $validated['slug'] = $this->uniqueSlug($validated['slug'] ?? $validated['name'], CinemaVenue::class);
        $validated['currency'] = (string) config('atutu.cinema.currency', 'MMK');
        $validated['published_at'] = $validated['status'] === CinemaVenue::STATUS_PUBLISHED ? now() : null;

        CinemaVenue::query()->create($validated);

        return redirect()->route('admin.cinema.venues')->with('status', 'Cinema venue created.');
    }

    public function updateVenue(Request $request, CinemaVenue $venue): RedirectResponse
    {
        $validated = $this->validateVenue($request);

        if (isset($validated['slug']) && $validated['slug'] !== null && $validated['slug'] !== '') {
            $validated['slug'] = $this->uniqueSlug($validated['slug'], CinemaVenue::class, $venue->id);
        } else {
            unset($validated['slug']);
        }

        $validated['published_at'] = $validated['status'] === CinemaVenue::STATUS_PUBLISHED
            ? ($venue->published_at ?? now())
            : null;

        $venue->fill($validated)->save();

        return redirect()->route('admin.cinema.venues')->with('status', 'Cinema venue updated.');
    }

    public function venueStatus(Request $request, CinemaVenue $venue): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(CinemaVenue::STATUSES)],
        ]);

        $venue->forceFill([
            'status' => $validated['status'],
            'published_at' => $validated['status'] === CinemaVenue::STATUS_PUBLISHED ? ($venue->published_at ?? now()) : null,
        ])->save();

        return redirect()->route('admin.cinema.venues')->with('status', 'Cinema venue status updated.');
    }

    public function storeMovie(Request $request): RedirectResponse
    {
        $validated = $this->validateMovie($request);

        $validated['slug'] = $this->uniqueSlug($validated['slug'] ?? $validated['title'], CinemaMovie::class);
        $validated['published_at'] = $validated['status'] === CinemaMovie::STATUS_PUBLISHED ? now() : null;

        CinemaMovie::query()->create($validated);

        return redirect()->route('admin.cinema.movies')->with('status', 'Movie created.');
    }

    public function updateMovie(Request $request, CinemaMovie $movie): RedirectResponse
    {
        $validated = $this->validateMovie($request);

        if (isset($validated['slug']) && $validated['slug'] !== null && $validated['slug'] !== '') {
            $validated['slug'] = $this->uniqueSlug($validated['slug'], CinemaMovie::class, $movie->id);
        } else {
            unset($validated['slug']);
        }

        $validated['published_at'] = $validated['status'] === CinemaMovie::STATUS_PUBLISHED
            ? ($movie->published_at ?? now())
            : null;

        $movie->fill($validated)->save();

        return redirect()->route('admin.cinema.movies')->with('status', 'Movie updated.');
    }

    public function movieStatus(Request $request, CinemaMovie $movie): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(CinemaMovie::STATUSES)],
        ]);

        $movie->forceFill([
            'status' => $validated['status'],
            'published_at' => $validated['status'] === CinemaMovie::STATUS_PUBLISHED ? ($movie->published_at ?? now()) : null,
        ])->save();

        return redirect()->route('admin.cinema.movies')->with('status', 'Movie status updated.');
    }

    public function storeShowtime(Request $request, CinemaTicketingService $cinema): RedirectResponse
    {
        $validated = $request->validate([
            'cinema_venue_id' => ['required', 'integer', 'exists:cinema_venues,id'],
            'cinema_movie_id' => ['required', 'integer', 'exists:cinema_movies,id'],
            'screen_name' => ['required', 'string', 'max:80'],
            'starts_at' => ['required', 'date', 'after:now'],
            'ends_at' => ['nullable', 'date'],
            'base_price' => ['required', 'integer', 'min:0', 'max:100000000'],
            'total_seats' => ['nullable', 'integer', 'min:1', 'max:5000'],
            'seat_rows' => ['nullable', 'integer', 'min:1', 'max:52'],
            'seats_per_row' => ['nullable', 'integer', 'min:1', 'max:60'],
            'aisle_after' => ['nullable', 'integer', 'min:0', 'max:60'],
            'sales_start_at' => ['nullable', 'date'],
            'sales_end_at' => ['nullable', 'date'],
        ]);

        if (empty($validated['total_seats']) && (empty($validated['seat_rows']) || empty($validated['seats_per_row']))) {
            throw ValidationException::withMessages([
                'total_seats' => ['Enter either total seats or a seat row layout.'],
            ]);
        }

        $cinema->createShowtime($validated, $request->user());

        return redirect()->route('admin.cinema.showtimes')->with('status', 'Showtime scheduled.');
    }

    public function rescheduleShowtime(Request $request, CinemaShowtime $showtime, CinemaTicketingService $cinema): RedirectResponse
    {
        $validated = $request->validate([
            'starts_at' => ['required', 'date'],
            'screen_name' => ['nullable', 'string', 'max:80'],
            'base_price' => ['nullable', 'integer', 'min:0', 'max:100000000'],
        ]);

        $cinema->rescheduleShowtime($showtime, $validated, $request->user());

        return redirect()->route('admin.cinema.showtimes')->with('status', 'Showtime rescheduled and buyers notified.');
    }

    public function cancelShowtime(Request $request, CinemaShowtime $showtime, CinemaTicketingService $cinema): RedirectResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:300'],
        ]);

        $result = $cinema->cancelShowtime($showtime, $request->user(), $validated['reason'] ?? null);

        return redirect()->route('admin.cinema.showtimes')->with(
            'status',
            'Showtime cancelled. '.$result['orders_cancelled'].' order(s) refunded ('
                .Money::format($result['refund_total'], $showtime->currency).').',
        );
    }

    public function checkIn(Request $request, CinemaTicketingService $cinema): RedirectResponse
    {
        $validated = $request->validate([
            'cinema_showtime_id' => ['required', 'integer', 'exists:cinema_showtimes,id'],
            'code' => ['required', 'string', 'max:40'],
        ]);

        /** @var CinemaShowtime $showtime */
        $showtime = CinemaShowtime::query()->findOrFail((int) $validated['cinema_showtime_id']);
        $ticket = $cinema->checkIn($showtime, $validated['code'], $request->user());

        return redirect()->route('admin.cinema.tickets')->with(
            'status',
            'Ticket '.$ticket->code.' checked in'.($ticket->seat !== null ? ' (seat '.$ticket->seat.')' : '').'.',
        );
    }

    public function refundOrder(Request $request, CinemaOrder $order, CinemaTicketingService $cinema): RedirectResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:300'],
        ]);

        $cinema->cancel($order, $request->user(), $validated['reason'] ?? null, true);

        return redirect()->route('admin.cinema.sales')->with('status', 'Cinema order refunded.');
    }

    /**
     * @return array<string, int>
     */
    private function stats(): array
    {
        return [
            'movies' => CinemaMovie::query()->count(),
            'published' => CinemaMovie::query()->published()->count(),
            'venues' => CinemaVenue::query()->count(),
            'upcoming' => CinemaShowtime::query()->upcoming()->where('status', CinemaShowtime::STATUS_SCHEDULED)->count(),
            'cancelled' => CinemaShowtime::query()->where('status', CinemaShowtime::STATUS_CANCELLED)->count(),
            'tickets' => CinemaTicket::query()->whereIn('status', [CinemaTicket::STATUS_VALID, CinemaTicket::STATUS_USED])->count(),
            'today_tickets' => CinemaTicket::query()->whereDate('issued_at', now()->toDateString())->count(),
            'revenue' => (int) CinemaOrder::query()->where('status', CinemaOrder::STATUS_PAID)->sum('total'),
            'unsettled' => CinemaOrder::query()->where('status', CinemaOrder::STATUS_PAID)->whereNull('settled_at')->count(),
            'waitlist' => CinemaWaitlistEntry::query()->open()->count(),
            'watchlist' => CinemaWatchlistEntry::query()->count(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function validateVenue(Request $request): array
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'slug' => ['nullable', 'string', 'max:140', 'alpha_dash'],
            'description' => ['nullable', 'string', 'max:5000'],
            'address' => ['required', 'string', 'max:255'],
            'city' => ['required', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:30'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'amenities' => ['nullable', 'string', 'max:2000'],
            'images' => ['nullable', 'string', 'max:5000'],
            'screen_count' => ['nullable', 'integer', 'min:1', 'max:50'],
            'cover_image_url' => ['nullable', 'url', 'max:500'],
            'provider_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'status' => ['required', Rule::in(CinemaVenue::STATUSES)],
            'is_featured' => ['nullable', 'boolean'],
        ]);

        $validated['amenities'] = $this->linesToArray($validated['amenities'] ?? null);
        $validated['images'] = $this->linesToArray($validated['images'] ?? null);
        $validated['screen_count'] = (int) ($validated['screen_count'] ?? 1);
        $validated['is_featured'] = $request->boolean('is_featured');

        return $validated;
    }

    /**
     * @return array<string, mixed>
     */
    private function validateMovie(Request $request): array
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'slug' => ['nullable', 'string', 'max:160', 'alpha_dash'],
            'synopsis' => ['nullable', 'string', 'max:5000'],
            'genres' => ['nullable', 'string', 'max:500'],
            'duration_minutes' => ['required', 'integer', 'min:1', 'max:600'],
            'age_rating' => ['required', Rule::in(CinemaMovie::AGE_RATINGS)],
            'language' => ['nullable', 'string', 'max:60'],
            'release_date' => ['nullable', 'date_format:Y-m-d'],
            'poster_url' => ['nullable', 'url', 'max:500'],
            'backdrop_url' => ['nullable', 'url', 'max:500'],
            'trailer_url' => ['nullable', 'url', 'max:500'],
            'status' => ['required', Rule::in(CinemaMovie::STATUSES)],
            'is_featured' => ['nullable', 'boolean'],
        ]);

        $validated['genres'] = $this->linesToArray($validated['genres'] ?? null);
        $validated['is_featured'] = $request->boolean('is_featured');

        return $validated;
    }
}
