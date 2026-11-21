<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Http\Controllers\Admin\Concerns\ManagesCatalogInputs;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Tours\Models\Tour;
use App\Modules\Tours\Models\TourBooking;
use App\Modules\Tours\Models\TourDeparture;
use App\Modules\Tours\Services\TourBookingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class AdminToursController extends Controller
{
    use InteractsWithAdminPanel;
    use ManagesCatalogInputs;

    public function index(Request $request): View
    {
        $stats = [
            'tours' => Tour::query()->count(),
            'published' => Tour::query()->published()->count(),
            'upcoming' => TourDeparture::query()->upcoming()->where('status', TourDeparture::STATUS_SCHEDULED)->count(),
            'bookings' => TourBooking::query()->count(),
            'travellers' => (int) TourBooking::query()
                ->whereIn('status', [TourBooking::STATUS_CONFIRMED, TourBooking::STATUS_COMPLETED])
                ->sum('participants'),
            'revenue' => (int) TourBooking::query()->where('payment_status', TourBooking::PAYMENT_PAID)->sum('total'),
        ];

        $tours = Tour::query()
            ->withCount(['departures as upcoming_departures_count' => fn ($query) => $query->upcoming()])
            ->latest('id')
            ->limit(40)
            ->get();

        $departures = TourDeparture::query()
            ->with('tour')
            ->orderByDesc('starts_at')
            ->limit(40)
            ->get();

        $bookings = TourBooking::query()
            ->with(['tour', 'departure', 'guest'])
            ->latest('id')
            ->limit(40)
            ->get();

        return view('admin.tours.index', [
            'stats' => $stats,
            'tours' => $tours,
            'departures' => $departures,
            'bookings' => $bookings,
            'categories' => Tour::CATEGORIES,
            'statuses' => Tour::STATUSES,
        ]);
    }

    public function storeTour(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'slug' => ['nullable', 'string', 'max:160', 'alpha_dash'],
            'summary' => ['nullable', 'string', 'max:300'],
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

        $validated['slug'] = $this->uniqueSlug($validated['slug'] ?? $validated['title'], Tour::class);
        $validated['includes'] = $this->linesToArray($validated['includes'] ?? null);
        $validated['excludes'] = $this->linesToArray($validated['excludes'] ?? null);
        $validated['images'] = $this->linesToArray($validated['images'] ?? null);
        $validated['base_price'] = (int) $validated['base_price'];
        $validated['min_participants'] = (int) ($validated['min_participants'] ?? 1);
        $validated['max_participants'] = max(
            $validated['min_participants'],
            (int) ($validated['max_participants'] ?? 10),
        );
        $validated['is_featured'] = $request->boolean('is_featured');
        $validated['operator_name'] = trim((string) ($validated['operator_name'] ?? '')) ?: 'Atutu Tours';
        $validated['currency'] = (string) config('atutu.tours.currency', 'MMK');
        $validated['published_at'] = $validated['status'] === Tour::STATUS_PUBLISHED ? now() : null;

        Tour::query()->create($validated);

        return redirect()->route('admin.tours.index')->with('status', 'Tour created.');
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
        $validated['starts_at'] = Carbon::parse($validated['starts_at']);
        $validated['ends_at'] = isset($validated['ends_at'])
            ? Carbon::parse($validated['ends_at'])
            : $validated['starts_at']->copy()->addMinutes((int) $tour->duration_minutes);
        $validated['sales_start_at'] = isset($validated['sales_start_at']) ? Carbon::parse($validated['sales_start_at']) : null;
        $validated['sales_end_at'] = isset($validated['sales_end_at']) ? Carbon::parse($validated['sales_end_at']) : null;
        $validated['capacity'] = (int) $validated['capacity'];
        $validated['participants'] = 0;
        $validated['price'] = (int) ($validated['price'] ?? $tour->base_price);
        $validated['status'] = TourDeparture::STATUS_SCHEDULED;

        TourDeparture::query()->create($validated);

        return redirect()->route('admin.tours.index')->with('status', 'Departure scheduled.');
    }

    public function departureStatus(Request $request, TourDeparture $departure): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(TourDeparture::STATUSES)],
        ]);

        $departure->forceFill(['status' => $validated['status']])->save();

        return redirect()->route('admin.tours.index')->with('status', 'Departure updated.');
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
}
