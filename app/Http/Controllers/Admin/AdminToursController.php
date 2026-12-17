<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Http\Controllers\Admin\Concerns\ManagesCatalogInputs;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Tours\Models\Tour;
use App\Modules\Tours\Models\TourBooking;
use App\Modules\Tours\Models\TourDeparture;
use App\Modules\Tours\Services\TourBookingService;
use App\Modules\Wallet\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminToursController extends Controller
{
    use InteractsWithAdminPanel;
    use ManagesCatalogInputs;

    public function index(Request $request): View
    {
        $filters = $this->indexFilters($request);

        $tours = $this->tourQuery($filters)
            ->withCount(['departures as upcoming_departures_count' => fn (Builder $query) => $query->upcoming()])
            ->with('provider:id,name')
            ->latest('id')
            ->paginate(20, ['*'], 'tours_page')
            ->withQueryString();

        $performance = $this->performance($tours->getCollection()->pluck('id'));
        $coverage = $this->coverage($tours->getCollection()->pluck('id'));

        $departures = TourDeparture::query()
            ->with(['tour:id,title,slug,currency,base_price,duration_minutes'])
            ->withCount(['bookings as confirmed_bookings_count' => fn (Builder $query) => $query->where('status', TourBooking::STATUS_CONFIRMED)])
            ->when(
                $filters['departure_tour_id'] !== null,
                fn (Builder $query) => $query->where('tour_id', (int) $filters['departure_tour_id']),
            )
            ->when(
                $filters['departure_status'] !== null,
                fn (Builder $query) => $query->where('status', $filters['departure_status']),
            )
            ->when(
                $filters['departure_window'] === 'upcoming',
                fn (Builder $query) => $query->upcoming(),
            )
            ->when(
                $filters['departure_window'] === 'past',
                fn (Builder $query) => $query->where('starts_at', '<', now()),
            )
            ->orderBy(
                'starts_at',
                $filters['departure_window'] === 'upcoming' ? 'asc' : 'desc',
            )
            ->paginate(20, ['*'], 'departures_page')
            ->withQueryString();

        $bookings = TourBooking::query()
            ->with(['tour:id,title', 'departure:id,starts_at', 'guest:id,name,phone', 'provider:id,name'])
            ->when(
                $filters['booking_tour_id'] !== null,
                fn (Builder $query) => $query->where('tour_id', (int) $filters['booking_tour_id']),
            )
            ->when(
                $filters['booking_status'] !== null,
                fn (Builder $query) => $query->where('status', $filters['booking_status']),
            )
            ->when(
                $filters['payment_status'] !== null,
                fn (Builder $query) => $query->where('payment_status', $filters['payment_status']),
            )
            ->when(
                $filters['reference'] !== '',
                fn (Builder $query) => $query->where('reference', 'like', '%'.$filters['reference'].'%'),
            )
            ->tap(fn (Builder $query) => $this->applyDateRange($query, $request))
            ->latest('id')
            ->paginate(20, ['*'], 'bookings_page')
            ->withQueryString();

        $upcoming = fn () => TourDeparture::query()
            ->upcoming()
            ->where('status', TourDeparture::STATUS_SCHEDULED);

        $seatsTotal = (int) $upcoming()->sum('capacity');
        $seatsSold = (int) $upcoming()->sum('participants');

        $stats = [
            'tours' => Tour::query()->count(),
            'published' => Tour::query()->published()->count(),
            'draft' => Tour::query()->where('status', Tour::STATUS_DRAFT)->count(),
            'upcoming' => $upcoming()->count(),
            'on_sale' => TourDeparture::query()->onSale()->count(),
            'seats_total' => $seatsTotal,
            'seats_sold' => $seatsSold,
            'occupancy' => $seatsTotal > 0 ? (int) round($seatsSold / $seatsTotal * 100) : 0,
            'bookings' => TourBooking::query()->count(),
            'confirmed' => TourBooking::query()->where('status', TourBooking::STATUS_CONFIRMED)->count(),
            'travellers' => (int) TourBooking::query()
                ->whereIn('status', [TourBooking::STATUS_CONFIRMED, TourBooking::STATUS_COMPLETED])
                ->sum('participants'),
            'today' => TourBooking::query()->whereDate('created_at', now()->toDateString())->count(),
            'revenue' => (int) TourBooking::query()
                ->where('payment_status', TourBooking::PAYMENT_PAID)
                ->sum('total'),
            'refunded' => (int) TourBooking::query()->sum('refund_amount'),
            'unsettled' => TourBooking::query()
                ->where('status', TourBooking::STATUS_COMPLETED)
                ->whereNull('settled_at')->count(),
            'unsettled_amount' => (int) TourBooking::query()
                ->where('status', TourBooking::STATUS_COMPLETED)
                ->whereNull('settled_at')
                ->sum('total'),
            'cancelled' => TourBooking::query()->where('status', TourBooking::STATUS_CANCELLED)->count(),
        ];

        return view('admin.tours.index', [
            'stats' => $stats,
            'tours' => $tours,
            'departures' => $departures,
            'bookings' => $bookings,
            'performance' => $performance,
            'coverage' => $coverage,
            'filters' => $filters,
            'tourOptions' => $this->tourOptions(),
            'cities' => Tour::query()->distinct()->orderBy('city')->pluck('city'),
            'categories' => Tour::CATEGORIES,
            'statuses' => Tour::STATUSES,
            'departureStatuses' => [TourDeparture::STATUS_SCHEDULED, TourDeparture::STATUS_COMPLETED],
            'bookingStatuses' => TourBooking::STATUSES,
            'currency' => (string) config('atutu.tours.currency', 'MMK'),
        ]);
    }

    public function storeTour(Request $request): RedirectResponse
    {
        $validated = $this->validateTour($request);
        $payload = $this->tourPayload($validated);

        $payload['slug'] = $this->uniqueSlug($payload['slug'] ?: $payload['title'], Tour::class);
        $payload['currency'] = (string) config('atutu.tours.currency', 'MMK');
        $payload['published_at'] = $payload['status'] === Tour::STATUS_PUBLISHED ? now() : null;

        Tour::query()->create($payload);

        return redirect()->route('admin.tours.index')->with('status', 'Tour created.');
    }

    public function updateTour(Request $request, Tour $tour): RedirectResponse
    {
        $validated = $this->validateTour($request);
        $payload = $this->tourPayload($validated);

        if (($payload['slug'] ?? '') !== '') {
            $payload['slug'] = $this->uniqueSlug($payload['slug'], Tour::class, $tour->id);
        } else {
            unset($payload['slug']);
        }

        $payload['published_at'] = $payload['status'] === Tour::STATUS_PUBLISHED
            ? ($tour->published_at ?? now())
            : null;

        $tour->fill($payload)->save();

        return redirect()->route('admin.tours.index')->with('status', 'Tour updated.');
    }

    public function tourStatus(Request $request, Tour $tour): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(Tour::STATUSES)],
        ]);

        $tour->forceFill([
            'status' => $validated['status'],
            'published_at' => $validated['status'] === Tour::STATUS_PUBLISHED ? ($tour->published_at ?? now()) : null,
        ])->save();

        return redirect()->route('admin.tours.index')->with('status', 'Tour status updated.');
    }

    public function storeDeparture(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'tour_id' => ['required', 'integer', 'exists:tours,id'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['nullable', 'date', 'after:starts_at'],
            'capacity' => ['required', 'integer', 'min:1', 'max:500'],
            'price' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'sales_start_at' => ['nullable', 'date'],
            'sales_end_at' => ['nullable', 'date', 'after:sales_start_at'],
        ]);

        $tour = Tour::query()->findOrFail($validated['tour_id']);
        $startsAt = Carbon::parse($validated['starts_at']);

        TourDeparture::query()->create([
            'tour_id' => $tour->id,
            'starts_at' => $startsAt,
            'ends_at' => isset($validated['ends_at'])
                ? Carbon::parse($validated['ends_at'])
                : $startsAt->copy()->addMinutes((int) $tour->duration_minutes),
            'capacity' => (int) $validated['capacity'],
            'participants' => 0,
            'price' => (int) ($validated['price'] ?? $tour->base_price),
            'sales_start_at' => isset($validated['sales_start_at']) ? Carbon::parse($validated['sales_start_at']) : null,
            'sales_end_at' => isset($validated['sales_end_at']) ? Carbon::parse($validated['sales_end_at']) : null,
            'status' => TourDeparture::STATUS_SCHEDULED,
        ]);

        return redirect()->route('admin.tours.index')->with('status', 'Departure scheduled.');
    }

    public function updateDeparture(Request $request, TourDeparture $departure, TourBookingService $tours): RedirectResponse
    {
        $tours->reschedule($departure, $request->validate([
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date'],
            'capacity' => ['nullable', 'integer', 'min:1', 'max:500'],
            'price' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'sales_start_at' => ['nullable', 'date'],
            'sales_end_at' => ['nullable', 'date'],
        ]));

        return redirect()->route('admin.tours.index')->with('status', 'Departure rescheduled.');
    }

    public function departureStatus(Request $request, TourDeparture $departure): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in([TourDeparture::STATUS_SCHEDULED, TourDeparture::STATUS_COMPLETED])],
        ]);

        $departure->forceFill(['status' => $validated['status']])->save();

        return redirect()->route('admin.tours.index')->with('status', 'Departure marked '.$validated['status'].'.');
    }

    public function cancelDeparture(Request $request, TourDeparture $departure, TourBookingService $tours, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:300'],
        ]);

        $result = $tours->cancelDeparture($departure, $request->user(), $validated['reason'] ?? null);

        $audit->log('admin.tour_departure_cancelled', $request->user(), $departure, [
            'bookings_cancelled' => $result['bookings_cancelled'],
            'refund_total' => $result['refund_total'],
            'reason' => $validated['reason'] ?? null,
        ]);

        $currency = (string) ($departure->tour?->currency ?: config('atutu.tours.currency', 'MMK'));

        return redirect()->route('admin.tours.index')->with(
            'status',
            'Departure cancelled. '.$result['bookings_cancelled'].' booking(s) refunded ('
                .Money::format($result['refund_total'], $currency).').',
        );
    }

    public function cancelBooking(Request $request, TourBooking $booking, TourBookingService $tours): RedirectResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:300'],
        ]);

        $tours->cancel($booking, $request->user(), $validated['reason'] ?? null, true);

        return redirect()->route('admin.tours.index')->with('status', 'Booking cancelled and refunded.');
    }

    public function completeBooking(Request $request, TourBooking $booking, TourBookingService $tours): RedirectResponse
    {
        $tours->complete($booking, $request->user());

        return redirect()->route('admin.tours.index')->with('status', 'Booking completed and settled.');
    }

    public function export(Request $request, AuditLogger $audit): StreamedResponse
    {
        $filters = $this->indexFilters($request);

        $tours = $this->tourQuery($filters)
            ->with('provider:id,name')
            ->withCount(['departures as upcoming_departures_count' => fn (Builder $query) => $query->upcoming()])
            ->orderBy('title')
            ->limit(2000)
            ->get();

        $performance = $this->performance($tours->pluck('id'));
        $coverage = $this->coverage($tours->pluck('id'));

        $audit->log('admin.tours_exported', $request->user(), null, $filters);

        return $this->csvDownload(
            'atutu-tours-'.now()->format('Ymd-His').'.csv',
            [
                'ID',
                'Title',
                'Slug',
                'Category',
                'City',
                'Operator',
                'Provider',
                'Status',
                'Featured',
                'Duration minutes',
                'Base price',
                'Currency',
                'Upcoming departures',
                'Next departure',
                'Seats sold',
                'Seats capacity',
                'Bookings',
                'Travellers',
                'Revenue',
                'Refunded',
            ],
            $tours->map(fn (Tour $tour) => [
                'id' => $tour->id,
                'title' => $tour->title,
                'slug' => $tour->slug,
                'category' => $tour->category,
                'city' => $tour->city,
                'operator' => $tour->operator_name,
                'provider' => $tour->provider?->name,
                'status' => $tour->status,
                'featured' => $tour->is_featured ? 'yes' : 'no',
                'duration' => (int) $tour->duration_minutes,
                'price' => (int) $tour->base_price,
                'currency' => $tour->currency,
                'upcoming' => (int) $tour->upcoming_departures_count,
                'next' => $coverage->get($tour->id)?->next_starts_at,
                'sold' => (int) ($coverage[$tour->id]->sold_agg ?? 0),
                'capacity' => (int) ($coverage[$tour->id]->capacity_agg ?? 0),
                'bookings' => (int) ($performance[$tour->id]->bookings_agg ?? 0),
                'travellers' => (int) ($performance[$tour->id]->seats_agg ?? 0),
                'revenue' => (int) ($performance[$tour->id]->revenue_agg ?? 0),
                'refunded' => (int) ($performance[$tour->id]->refunded_agg ?? 0),
            ])->values()->all(),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function indexFilters(Request $request): array
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'category' => ['nullable', Rule::in(Tour::CATEGORIES)],
            'city' => ['nullable', 'string', 'max:120'],
            'tour_status' => ['nullable', Rule::in(Tour::STATUSES)],
            'featured_only' => ['nullable', Rule::in(['1'])],
            'departure_tour_id' => ['nullable', 'integer', 'min:1'],
            'departure_window' => ['nullable', Rule::in(['upcoming', 'past', 'all'])],
            'departure_status' => ['nullable', Rule::in(TourDeparture::STATUSES)],
            'booking_tour_id' => ['nullable', 'integer', 'min:1'],
            'booking_status' => ['nullable', Rule::in(TourBooking::STATUSES)],
            'payment_status' => ['nullable', Rule::in([TourBooking::PAYMENT_PAID, TourBooking::PAYMENT_REFUNDED])],
            'reference' => ['nullable', 'string', 'max:40'],
        ]);

        return [
            'q' => trim((string) ($filters['q'] ?? '')),
            'category' => $filters['category'] ?? null,
            'city' => $filters['city'] ?? null,
            'tour_status' => $filters['tour_status'] ?? null,
            'featured_only' => ($filters['featured_only'] ?? '') === '1',
            'departure_tour_id' => isset($filters['departure_tour_id']) ? (int) $filters['departure_tour_id'] : null,
            'departure_window' => $filters['departure_window'] ?? 'upcoming',
            'departure_status' => $filters['departure_status'] ?? null,
            'booking_tour_id' => isset($filters['booking_tour_id']) ? (int) $filters['booking_tour_id'] : null,
            'booking_status' => $filters['booking_status'] ?? null,
            'payment_status' => $filters['payment_status'] ?? null,
            'reference' => trim((string) ($filters['reference'] ?? '')),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function tourQuery(array $filters): Builder
    {
        $search = $filters['q'];
        $like = '%'.$search.'%';

        return Tour::query()
            ->when($search !== '', function (Builder $query) use ($like): void {
                $query->where(fn (Builder $inner) => $inner
                    ->where('title', 'like', $like)
                    ->orWhere('slug', 'like', $like)
                    ->orWhere('city', 'like', $like)
                    ->orWhere('operator_name', 'like', $like));
            })
            ->when(
                $filters['category'] !== null,
                fn (Builder $query) => $query->where('category', $filters['category']),
            )
            ->when(
                $filters['city'] !== null,
                fn (Builder $query) => $query->where('city', $filters['city']),
            )
            ->when(
                $filters['tour_status'] !== null,
                fn (Builder $query) => $query->where('status', $filters['tour_status']),
            )
            ->when(
                $filters['featured_only'],
                fn (Builder $query) => $query->where('is_featured', true),
            );
    }

    /**
     * Booking totals keyed by tour id.
     *
     * @param  Collection<int, int>  $tourIds
     * @return Collection<int, object>
     */
    private function performance(Collection $tourIds): Collection
    {
        if ($tourIds->isEmpty()) {
            return collect();
        }

        return TourBooking::query()
            ->selectRaw('tour_id')
            ->selectRaw('count(*) as bookings_agg')
            ->selectRaw('coalesce(sum(participants), 0) as seats_agg')
            ->selectRaw(
                'coalesce(sum(case when payment_status = ? then total else 0 end), 0) as revenue_agg',
                [TourBooking::PAYMENT_PAID],
            )
            ->selectRaw('coalesce(sum(refund_amount), 0) as refunded_agg')
            ->whereIn('tour_id', $tourIds)
            ->groupBy('tour_id')
            ->get()
            ->keyBy('tour_id');
    }

    /**
     * Upcoming seat coverage keyed by tour id.
     *
     * @param  Collection<int, int>  $tourIds
     * @return Collection<int, object>
     */
    private function coverage(Collection $tourIds): Collection
    {
        if ($tourIds->isEmpty()) {
            return collect();
        }

        return TourDeparture::query()
            ->selectRaw('tour_id')
            ->selectRaw('count(*) as departures_agg')
            ->selectRaw('min(starts_at) as next_starts_at')
            ->selectRaw('coalesce(sum(capacity), 0) as capacity_agg')
            ->selectRaw('coalesce(sum(participants), 0) as sold_agg')
            ->whereIn('tour_id', $tourIds)
            ->where('status', TourDeparture::STATUS_SCHEDULED)
            ->upcoming()
            ->groupBy('tour_id')
            ->get()
            ->keyBy('tour_id');
    }

    /**
     * @return Collection<int, object>
     */
    private function tourOptions(): Collection
    {
        return Tour::query()->orderBy('title')->limit(200)->get(['id', 'title', 'status']);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateTour(Request $request): array
    {
        return $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'slug' => ['nullable', 'string', 'max:160', 'alpha_dash'],
            'summary' => ['nullable', 'string', 'max:500'],
            'description' => ['nullable', 'string', 'max:8000'],
            'category' => ['required', Rule::in(Tour::CATEGORIES)],
            'city' => ['required', 'string', 'max:120'],
            'meeting_point' => ['nullable', 'string', 'max:255'],
            'duration_minutes' => ['required', 'integer', 'min:30', 'max:20160'],
            'includes' => ['nullable', 'string', 'max:3000'],
            'excludes' => ['nullable', 'string', 'max:3000'],
            'images' => ['nullable', 'string', 'max:5000'],
            'cover_image_url' => ['nullable', 'url', 'max:500'],
            'base_price' => ['required', 'integer', 'min:0', 'max:100000000'],
            'min_participants' => ['nullable', 'integer', 'min:1', 'max:100'],
            'max_participants' => ['nullable', 'integer', 'min:1', 'max:200'],
            'operator_name' => ['nullable', 'string', 'max:160'],
            'provider_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'status' => ['required', Rule::in(Tour::STATUSES)],
            'is_featured' => ['nullable', 'boolean'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function tourPayload(array $validated): array
    {
        $validated['includes'] = $this->linesToArray($validated['includes'] ?? null);
        $validated['excludes'] = $this->linesToArray($validated['excludes'] ?? null);
        $validated['images'] = $this->linesToArray($validated['images'] ?? null);
        $validated['base_price'] = (int) $validated['base_price'];
        $validated['min_participants'] = (int) ($validated['min_participants'] ?? 1);
        $validated['max_participants'] = max(
            $validated['min_participants'],
            (int) ($validated['max_participants'] ?? 10),
        );
        $validated['is_featured'] = filter_var($validated['is_featured'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $validated['operator_name'] = trim((string) ($validated['operator_name'] ?? '')) ?: 'Atutu Tours';

        return $validated;
    }
}
