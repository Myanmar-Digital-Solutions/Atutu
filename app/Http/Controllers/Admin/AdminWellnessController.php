<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Http\Controllers\Admin\Concerns\ManagesCatalogInputs;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Wellness\Models\WellnessAppointment;
use App\Modules\Wellness\Models\WellnessService;
use App\Modules\Wellness\Models\WellnessVenue;
use App\Modules\Wellness\Services\WellnessBookingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class AdminWellnessController extends Controller
{
    use InteractsWithAdminPanel;
    use ManagesCatalogInputs;

    public function index(Request $request): View
    {
        $stats = [
            'venues' => WellnessVenue::query()->count(),
            'published' => WellnessVenue::query()->published()->count(),
            'services' => WellnessService::query()->where('is_active', true)->count(),
            'appointments' => WellnessAppointment::query()->count(),
            'upcoming' => WellnessAppointment::query()
                ->whereIn('status', [WellnessAppointment::STATUS_CONFIRMED, WellnessAppointment::STATUS_CHECKED_IN])
                ->whereDate('appointment_date', '>=', now()->toDateString())
                ->count(),
            'revenue' => (int) WellnessAppointment::query()
                ->where('payment_status', WellnessAppointment::PAYMENT_PAID)
                ->sum('total'),
        ];

        $venues = WellnessVenue::query()
            ->withCount(['services' => fn ($query) => $query->where('is_active', true), 'appointments'])
            ->latest('id')
            ->limit(40)
            ->get();

        $appointments = WellnessAppointment::query()
            ->with(['venue', 'service', 'guest'])
            ->latest('id')
            ->limit(40)
            ->get();

        return view('admin.wellness.index', [
            'stats' => $stats,
            'venues' => $venues,
            'appointments' => $appointments,
            'types' => WellnessVenue::TYPES,
            'statuses' => WellnessVenue::STATUSES,
        ]);
    }

    public function storeVenue(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'slug' => ['nullable', 'string', 'max:140', 'alpha_dash'],
            'type' => ['required', Rule::in(WellnessVenue::TYPES)],
            'description' => ['nullable', 'string', 'max:5000'],
            'address' => ['required', 'string', 'max:255'],
            'city' => ['required', 'string', 'max:120'],
            'area' => ['nullable', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:30'],
            'images' => ['nullable', 'string', 'max:5000'],
            'cover_image_url' => ['nullable', 'url', 'max:500'],
            'open_time' => ['required', 'date_format:H:i'],
            'close_time' => ['required', 'date_format:H:i', 'after:open_time'],
            'provider_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'status' => ['required', Rule::in(WellnessVenue::STATUSES)],
            'is_featured' => ['nullable', 'boolean'],
        ]);

        $validated['slug'] = $this->uniqueSlug($validated['slug'] ?? $validated['name'], WellnessVenue::class);
        $validated['images'] = $this->linesToArray($validated['images'] ?? null);
        $validated['is_featured'] = $request->boolean('is_featured');
        $validated['currency'] = (string) config('atutu.wellness.currency', 'MMK');
        $validated['published_at'] = $validated['status'] === WellnessVenue::STATUS_PUBLISHED ? now() : null;

        WellnessVenue::query()->create($validated);

        return redirect()->route('admin.wellness.index')->with('status', 'Wellness venue created.');
    }

    public function venueStatus(Request $request, WellnessVenue $venue): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(WellnessVenue::STATUSES)],
        ]);

        $venue->forceFill([
            'status' => $validated['status'],
            'published_at' => $validated['status'] === WellnessVenue::STATUS_PUBLISHED ? ($venue->published_at ?? now()) : null,
        ])->save();

        return redirect()->route('admin.wellness.index')->with('status', 'Venue status updated.');
    }

    public function storeService(Request $request, WellnessVenue $venue): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'type' => ['required', 'string', 'max:60'],
            'description' => ['nullable', 'string', 'max:2000'],
            'duration_minutes' => ['required', 'integer', 'min:15', 'max:480'],
            'price' => ['required', 'integer', 'min:0', 'max:100000000'],
            'capacity' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $venue->services()->create([
            'name' => $validated['name'],
            'type' => $validated['type'],
            'description' => $validated['description'] ?? null,
            'duration_minutes' => (int) $validated['duration_minutes'],
            'price' => (int) $validated['price'],
            'capacity' => (int) ($validated['capacity'] ?? 1),
            'is_active' => true,
            'position' => (int) $venue->services()->max('position') + 1,
        ]);

        return redirect()->route('admin.wellness.index')->with('status', 'Service added.');
    }

    public function cancelAppointment(Request $request, WellnessAppointment $appointment, WellnessBookingService $wellness): RedirectResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:300'],
        ]);

        $wellness->cancel($appointment, $request->user(), $validated['reason'] ?? null, true);

        return redirect()->route('admin.wellness.index')->with('status', 'Appointment cancelled and refunded.');
    }

    public function checkInAppointment(Request $request, WellnessAppointment $appointment, WellnessBookingService $wellness): RedirectResponse
    {
        $wellness->checkIn($appointment, $request->user());

        return redirect()->route('admin.wellness.index')->with('status', 'Appointment checked in.');
    }

    public function completeAppointment(Request $request, WellnessAppointment $appointment, WellnessBookingService $wellness): RedirectResponse
    {
        $wellness->complete($appointment, $request->user());

        return redirect()->route('admin.wellness.index')->with('status', 'Appointment completed and settled.');
    }
}
