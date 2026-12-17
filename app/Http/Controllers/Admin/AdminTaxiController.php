<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Taxi\Models\TaxiDriver;
use App\Modules\Taxi\Models\TaxiFixedRoute;
use App\Modules\Taxi\Models\TaxiRide;
use App\Modules\Taxi\Models\TaxiVehicleType;
use App\Modules\Taxi\Services\TaxiPlatformSettings;
use App\Modules\Taxi\Services\TaxiPricingService;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminTaxiController extends Controller
{
    use InteractsWithAdminPanel;

    public function __construct(
        private readonly TaxiPricingService $pricing,
        private readonly TaxiPlatformSettings $platformSettings,
    ) {}

    public function index(): View
    {
        $activeRides = TaxiRide::query()
            ->with(['rider', 'driver.user', 'vehicleType'])
            ->active()
            ->latest('id')
            ->limit(5)
            ->get();

        $pendingDrivers = TaxiDriver::query()
            ->with(['user', 'vehicleType'])
            ->where('status', TaxiDriver::STATUS_PENDING)
            ->oldest('id')
            ->limit(5)
            ->get();

        $stats = [
            'drivers' => TaxiDriver::query()->count(),
            'approved' => TaxiDriver::query()->where('status', TaxiDriver::STATUS_APPROVED)->count(),
            'online' => TaxiDriver::query()->where('online', true)->count(),
            'pending' => TaxiDriver::query()->where('status', TaxiDriver::STATUS_PENDING)->count(),
            'active_rides' => TaxiRide::query()->active()->count(),
            'rides_today' => TaxiRide::query()
                ->where('status', TaxiRide::STATUS_COMPLETED)
                ->where('completed_at', '>=', now()->startOfDay())
                ->count(),
            'gross_today' => (int) TaxiRide::query()
                ->where('status', TaxiRide::STATUS_COMPLETED)
                ->where('completed_at', '>=', now()->startOfDay())
                ->sum('final_fare'),
            'commission_today' => (int) TaxiRide::query()
                ->where('status', TaxiRide::STATUS_COMPLETED)
                ->where('completed_at', '>=', now()->startOfDay())
                ->sum('platform_fee'),
        ];

        return view('admin.taxi.index', compact('activeRides', 'pendingDrivers', 'stats'));
    }

    public function drivers(Request $request): View
    {
        $status = (string) $request->query('status', '');
        $search = trim((string) $request->query('q', ''));

        $drivers = TaxiDriver::query()
            ->with(['user', 'vehicleType'])
            ->when(
                in_array($status, TaxiDriver::STATUSES, true),
                fn ($query) => $query->where('status', $status),
            )
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    $query->where('plate_number', 'like', '%'.$search.'%')
                        ->orWhere('license_number', 'like', '%'.$search.'%')
                        ->orWhereHas('user', fn ($user) => $user
                            ->where('name', 'like', '%'.$search.'%')
                            ->orWhere('phone', 'like', '%'.$search.'%'));
                });
            })
            ->orderByRaw("case when status = 'pending' then 0 else 1 end")
            ->latest('id')
            ->paginate(100)
            ->withQueryString();

        $stats = [
            'total' => TaxiDriver::query()->count(),
            'pending' => TaxiDriver::query()->where('status', TaxiDriver::STATUS_PENDING)->count(),
            'approved' => TaxiDriver::query()->where('status', TaxiDriver::STATUS_APPROVED)->count(),
            'online' => TaxiDriver::query()->where('online', true)->count(),
        ];

        return view('admin.taxi.drivers', compact('drivers', 'stats', 'status', 'search'));
    }

    public function riders(Request $request): View
    {
        $search = trim((string) $request->query('q', ''));

        $riders = User::query()
            ->whereHas('taxiRides')
            ->withCount('taxiRides as rides_count')
            ->withCount([
                'taxiRides as completed_count' => fn ($query) => $query
                    ->where('status', TaxiRide::STATUS_COMPLETED),
            ])
            ->withSum(
                ['taxiRides as spend' => fn ($query) => $query->where('status', TaxiRide::STATUS_COMPLETED)],
                'final_fare',
            )
            ->withMax('taxiRides as last_ride_at', 'created_at')
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    $query->where('name', 'like', '%'.$search.'%')
                        ->orWhere('username', 'like', '%'.$search.'%')
                        ->orWhere('phone', 'like', '%'.$search.'%');
                });
            })
            ->orderByDesc('rides_count')
            ->paginate(100)
            ->withQueryString();

        $stats = [
            'riders' => (int) TaxiRide::query()->distinct()->count('rider_id'),
            'active_week' => (int) TaxiRide::query()
                ->where('created_at', '>=', now()->subDays(7))
                ->distinct()
                ->count('rider_id'),
            'repeat' => (int) DB::query()
                ->fromSub(
                    TaxiRide::query()
                        ->selectRaw('rider_id, count(*) as ride_count')
                        ->groupBy('rider_id'),
                    'rider_rides',
                )
                ->where('ride_count', '>=', 2)
                ->count(),
            'gross' => (int) TaxiRide::query()
                ->where('status', TaxiRide::STATUS_COMPLETED)
                ->sum('final_fare'),
        ];

        return view('admin.taxi.riders', compact('riders', 'stats', 'search'));
    }

    public function live(): View
    {
        $rides = TaxiRide::query()
            ->with(['rider', 'driver.user', 'vehicleType'])
            ->active()
            ->latest('id')
            ->limit(50)
            ->get();

        $drivers = TaxiDriver::query()
            ->with(['user', 'vehicleType'])
            ->where('status', TaxiDriver::STATUS_APPROVED)
            ->where('online', true)
            ->orderByDesc('location_updated_at')
            ->limit(50)
            ->get();

        $stats = [
            'active' => TaxiRide::query()->active()->count(),
            'searching' => TaxiRide::query()->where('status', TaxiRide::STATUS_SEARCHING)->count(),
            'on_trip' => TaxiRide::query()
                ->whereIn('status', [TaxiRide::STATUS_ARRIVED, TaxiRide::STATUS_IN_PROGRESS])
                ->count(),
            'scheduled' => TaxiRide::query()->where('status', TaxiRide::STATUS_SCHEDULED)->count(),
            'online' => TaxiDriver::query()
                ->where('status', TaxiDriver::STATUS_APPROVED)
                ->where('online', true)
                ->count(),
        ];

        return view('admin.taxi.live', compact('rides', 'drivers', 'stats'));
    }

    public function invoices(Request $request): View
    {
        $search = trim((string) $request->query('q', ''));

        $base = TaxiRide::query()
            ->where('status', TaxiRide::STATUS_COMPLETED)
            ->whereNotNull('final_fare');

        $this->applyDateRange($base, $request, 'completed_at');

        $base->when($search !== '', function ($query) use ($search) {
            $query->where(function ($query) use ($search) {
                $query->where('code', 'like', '%'.$search.'%')
                    ->orWhereHas('rider', fn ($user) => $user
                        ->where('name', 'like', '%'.$search.'%')
                        ->orWhere('phone', 'like', '%'.$search.'%'));
            });
        });

        $stats = [
            'count' => (clone $base)->count(),
            'gross' => (int) (clone $base)->sum('final_fare'),
            'commission' => (int) (clone $base)->sum('platform_fee'),
            'payouts' => (int) (clone $base)->sum('driver_earnings'),
        ];

        $invoices = (clone $base)
            ->with(['rider', 'driver.user'])
            ->latest('completed_at')
            ->paginate(100)
            ->withQueryString();

        return view('admin.taxi.invoices', compact('invoices', 'stats', 'search'));
    }

    public function showInvoice(TaxiRide $ride): View
    {
        abort_unless($ride->final_fare !== null && $ride->status === TaxiRide::STATUS_COMPLETED, 404);

        $ride->load(['rider', 'driver.user', 'driver.vehicleType', 'vehicleType', 'fixedRoute']);

        return view('admin.taxi.invoice', compact('ride'));
    }

    public function reports(Request $request): View
    {
        [$from, $to] = $this->dateRange($request);
        $from = $from ?? now()->subDays(29)->startOfDay();
        $to = $to ?? now()->endOfDay();

        $window = TaxiRide::query()->whereBetween('created_at', [$from, $to]);
        $completed = TaxiRide::query()
            ->where('status', TaxiRide::STATUS_COMPLETED)
            ->whereBetween('completed_at', [$from, $to]);

        $stats = [
            'rides' => (clone $window)->count(),
            'completed' => (clone $completed)->count(),
            'cancelled' => (clone $window)->where('status', TaxiRide::STATUS_CANCELLED)->count(),
            'gross' => (int) (clone $completed)->sum('final_fare'),
            'commission' => (int) (clone $completed)->sum('platform_fee'),
            'payouts' => (int) (clone $completed)->sum('driver_earnings'),
        ];

        $stats['average_fare'] = $stats['completed'] > 0
            ? (int) round($stats['gross'] / $stats['completed'])
            : 0;
        $stats['completion_rate'] = $stats['rides'] > 0
            ? (int) round($stats['completed'] / $stats['rides'] * 100)
            : 0;

        $rideSeries = $this->dailySeries($request, 'taxi_rides', 'created_at', 'COUNT(*)', 14);
        $grossSeries = $this->dailySeries(
            $request,
            'taxi_rides',
            'completed_at',
            'COALESCE(SUM(final_fare), 0)',
            14,
            fn ($query) => $query->where('status', TaxiRide::STATUS_COMPLETED),
        );

        $topDrivers = TaxiRide::query()
            ->where('status', TaxiRide::STATUS_COMPLETED)
            ->whereBetween('completed_at', [$from, $to])
            ->whereNotNull('driver_id')
            ->selectRaw('driver_id, count(*) as trips, sum(final_fare) as gross')
            ->groupBy('driver_id')
            ->orderByDesc('trips')
            ->limit(8)
            ->get();
        $topDrivers->load('driver.user');

        $driverItems = $topDrivers->map(fn (TaxiRide $row) => [
            'label' => $row->driver?->user?->displayName() ?? 'Deleted driver',
            'value' => (int) $row->trips,
        ]);

        $typeNames = TaxiVehicleType::query()->pluck('name', 'id');
        $typeItems = TaxiRide::query()
            ->where('status', TaxiRide::STATUS_COMPLETED)
            ->whereBetween('completed_at', [$from, $to])
            ->selectRaw('vehicle_type_id, count(*) as trips')
            ->groupBy('vehicle_type_id')
            ->orderByDesc('trips')
            ->get()
            ->map(fn (TaxiRide $row) => [
                'label' => $typeNames[$row->vehicle_type_id] ?? 'Deleted type',
                'value' => (int) $row->trips,
            ]);

        $statusRows = TaxiRide::query()
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $statusItems = collect(TaxiRide::STATUSES)
            ->map(fn (string $status) => [
                'label' => ucfirst(str_replace('_', ' ', $status)),
                'value' => (int) ($statusRows[$status] ?? 0),
            ])
            ->filter(fn (array $item) => $item['value'] > 0)
            ->values();

        return view('admin.taxi.reports', compact(
            'stats',
            'rideSeries',
            'grossSeries',
            'driverItems',
            'typeItems',
            'statusItems',
            'from',
            'to',
        ));
    }

    public function rides(Request $request): View
    {
        $status = (string) $request->query('status', '');
        $search = trim((string) $request->query('q', ''));

        $rides = $this->filteredRides($request)
            ->latest('id')
            ->paginate(100)
            ->withQueryString();

        $stats = [
            'completed' => TaxiRide::query()->where('status', TaxiRide::STATUS_COMPLETED)->count(),
            'cancelled' => TaxiRide::query()->where('status', TaxiRide::STATUS_CANCELLED)->count(),
            'gross' => (int) TaxiRide::query()->where('status', TaxiRide::STATUS_COMPLETED)->sum('final_fare'),
            'commission' => (int) TaxiRide::query()->where('status', TaxiRide::STATUS_COMPLETED)->sum('platform_fee'),
            'paid_out' => (int) TaxiRide::query()->where('status', TaxiRide::STATUS_COMPLETED)->sum('driver_earnings'),
        ];

        return view('admin.taxi.rides', compact('rides', 'stats', 'status', 'search'));
    }

    public function exportRides(Request $request, AuditLogger $audit): StreamedResponse
    {
        $rows = $this->filteredRides($request)
            ->latest('id')
            ->cursor()
            ->map(fn (TaxiRide $ride) => [
                $ride->id,
                $ride->code,
                $ride->created_at?->toDateTimeString(),
                $ride->rider?->displayName(),
                $ride->rider?->phone,
                $ride->driver?->user?->displayName(),
                $ride->driver?->plate_number,
                $ride->pickup_address,
                $ride->dropoff_address,
                $ride->distance_km,
                $ride->fare(),
                (int) $ride->platform_fee,
                (int) $ride->driver_earnings,
                $ride->currency,
                $ride->payment_method,
                $ride->status,
                $ride->completed_at?->toDateTimeString(),
                $ride->cancelled_at?->toDateTimeString(),
                $ride->cancellation_reason,
            ]);

        $audit->log('admin.taxi_rides_exported', $request->user(), null, [
            'status' => $request->query('status'),
            'q' => $request->query('q'),
        ]);

        return $this->csvDownload(
            'atutu-taxi-rides-'.now()->format('Ymd-His').'.csv',
            ['ID', 'Code', 'Requested', 'Rider', 'Rider phone', 'Driver', 'Plate', 'Pickup', 'Dropoff', 'Distance (km)', 'Fare', 'Commission', 'Driver earnings', 'Currency', 'Payment', 'Status', 'Completed', 'Cancelled', 'Cancellation reason'],
            $rows,
        );
    }

    private function filteredRides(Request $request): Builder
    {
        $status = (string) $request->query('status', '');
        $search = trim((string) $request->query('q', ''));

        return TaxiRide::query()
            ->with(['rider', 'driver.user', 'vehicleType'])
            ->when(
                in_array($status, TaxiRide::STATUSES, true),
                fn ($query) => $query->where('status', $status),
            )
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    $query->where('code', 'like', '%'.$search.'%')
                        ->orWhere('pickup_address', 'like', '%'.$search.'%')
                        ->orWhere('dropoff_address', 'like', '%'.$search.'%');
                });
            });
    }

    public function showRide(TaxiRide $ride): View
    {
        $ride->load([
            'rider',
            'driver.user',
            'driver.vehicleType',
            'vehicleType',
            'quote',
            'fixedRoute',
            'stops',
            'counters.driver.user',
            'events' => fn ($query) => $query->with('actor')->latest('id'),
        ]);

        return view('admin.taxi.ride', compact('ride'));
    }

    public function fixedRoutes(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $state = (string) $request->query('state', 'all');

        if (! in_array($state, ['all', 'active', 'hidden'], true)) {
            $state = 'all';
        }

        $routes = TaxiFixedRoute::query()
            ->with('vehicleType')
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($query) use ($search): void {
                    $query->where('name', 'like', "%{$search}%")
                        ->orWhere('code', 'like', "%{$search}%")
                        ->orWhere('pickup_address', 'like', "%{$search}%")
                        ->orWhere('dropoff_address', 'like', "%{$search}%");
                });
            })
            ->when($state === 'active', fn ($query) => $query->where('is_active', true))
            ->when($state === 'hidden', fn ($query) => $query->where('is_active', false))
            ->orderBy('sort_order')
            ->orderBy('id')
            ->paginate(100)
            ->withQueryString();

        $stats = [
            'routes' => TaxiFixedRoute::query()->count(),
            'active' => TaxiFixedRoute::query()->where('is_active', true)->count(),
            'average_fare' => (int) round((float) TaxiFixedRoute::query()->avg('fare')),
            'bidirectional' => TaxiFixedRoute::query()->where('bidirectional', true)->count(),
        ];

        return view('admin.taxi.fixed-routes', compact('routes', 'stats', 'search', 'state'));
    }

    public function createFixedRoute(): View
    {
        $route = new TaxiFixedRoute([
            'currency' => (string) config('atutu.taxi.currency', 'MMK'),
            'bidirectional' => true,
            'is_active' => true,
            'pickup_radius_m' => 1000,
            'dropoff_radius_m' => 1000,
        ]);

        return view('admin.taxi.fixed-route-form', [
            'route' => $route,
            'types' => TaxiVehicleType::query()->orderBy('sort_order')->orderBy('id')->get(),
        ]);
    }

    public function storeFixedRoute(Request $request, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate($this->fixedRouteRules());

        $route = TaxiFixedRoute::query()->create([
            ...$validated,
            'code' => $this->fixedRouteCode($validated['code'] ?? null, $validated['name']),
            'vehicle_type_id' => $validated['vehicle_type_id'] ?? null,
            'pickup_radius_m' => (int) ($validated['pickup_radius_m'] ?? 1000),
            'dropoff_radius_m' => (int) ($validated['dropoff_radius_m'] ?? 1000),
            'currency' => (string) config('atutu.taxi.currency', 'MMK'),
            'bidirectional' => $request->boolean('bidirectional'),
            'is_active' => $request->boolean('is_active'),
            'sort_order' => (int) ($validated['sort_order'] ?? 0),
        ]);

        $audit->log('admin.taxi_fixed_route_created', $request->user(), $route, [
            'fare' => $route->fare,
            'code' => $route->code,
        ]);

        return redirect()
            ->route('admin.taxi.fixed-routes')
            ->with('status', 'Fixed route created. Riders can now quote it as a flat fare.');
    }

    public function editFixedRoute(TaxiFixedRoute $fixedRoute): View
    {
        return view('admin.taxi.fixed-route-form', [
            'route' => $fixedRoute,
            'types' => TaxiVehicleType::query()->orderBy('sort_order')->orderBy('id')->get(),
        ]);
    }

    public function updateFixedRoute(
        Request $request,
        TaxiFixedRoute $fixedRoute,
        AuditLogger $audit,
    ): RedirectResponse {
        $validated = $request->validate($this->fixedRouteRules());

        $before = $fixedRoute->only(['fare', 'is_active', 'bidirectional']);

        $fixedRoute->forceFill([
            ...$validated,
            'code' => $this->fixedRouteCode($validated['code'] ?? null, $validated['name'], $fixedRoute),
            'vehicle_type_id' => $validated['vehicle_type_id'] ?? null,
            'pickup_radius_m' => (int) ($validated['pickup_radius_m'] ?? 1000),
            'dropoff_radius_m' => (int) ($validated['dropoff_radius_m'] ?? 1000),
            'bidirectional' => $request->boolean('bidirectional'),
            'is_active' => $request->boolean('is_active'),
            'sort_order' => (int) ($validated['sort_order'] ?? 0),
        ])->save();

        $audit->log('admin.taxi_fixed_route_updated', $request->user(), $fixedRoute, [
            'before' => $before,
            'after' => $fixedRoute->only(['fare', 'is_active', 'bidirectional']),
        ]);

        return redirect()
            ->route('admin.taxi.fixed-routes')
            ->with('status', 'Fixed route updated.');
    }

    public function toggleFixedRoute(
        Request $request,
        TaxiFixedRoute $fixedRoute,
        AuditLogger $audit,
    ): RedirectResponse {
        $fixedRoute->forceFill(['is_active' => ! $fixedRoute->is_active])->save();

        $audit->log('admin.taxi_fixed_route_toggled', $request->user(), $fixedRoute, [
            'is_active' => $fixedRoute->is_active,
        ]);

        return back()->with('status', $fixedRoute->is_active
            ? 'Fixed route is bookable again.'
            : 'Fixed route hidden from riders.');
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    private function fixedRouteRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'code' => ['nullable', 'string', 'max:40', 'alpha_dash'],
            'vehicle_type_id' => ['nullable', 'integer', 'exists:taxi_vehicle_types,id'],
            'pickup_lat' => ['required', 'numeric', 'between:-90,90'],
            'pickup_lng' => ['required', 'numeric', 'between:-180,180'],
            'pickup_address' => ['required', 'string', 'max:255'],
            'pickup_radius_m' => ['nullable', 'integer', 'min:50', 'max:20000'],
            'dropoff_lat' => ['required', 'numeric', 'between:-90,90'],
            'dropoff_lng' => ['required', 'numeric', 'between:-180,180'],
            'dropoff_address' => ['required', 'string', 'max:255'],
            'dropoff_radius_m' => ['nullable', 'integer', 'min:50', 'max:20000'],
            'fare' => ['required', 'integer', 'min:1'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:1000'],
        ];
    }

    private function fixedRouteCode(?string $code, string $name, ?TaxiFixedRoute $ignore = null): string
    {
        $base = $code !== null && trim($code) !== ''
            ? Str::upper(trim($code))
            : Str::upper(Str::slug($name, '-'));

        if ($base === '') {
            $base = 'TAXI-ROUTE';
        }

        $candidate = $base;
        $suffix = 2;

        while (TaxiFixedRoute::query()
            ->where('code', $candidate)
            ->when($ignore !== null, fn ($query) => $query->whereKeyNot($ignore->id))
            ->exists()) {
            $candidate = $base.'-'.$suffix;
            $suffix++;
        }

        return $candidate;
    }

    public function approve(Request $request, TaxiDriver $driver, AuditLogger $audit): RedirectResponse
    {
        $before = $driver->status;

        $driver->forceFill([
            'status' => TaxiDriver::STATUS_APPROVED,
            'approved_at' => now(),
            'rejected_at' => null,
            'suspended_at' => null,
            'rejection_reason' => null,
        ])->save();

        $audit->log('admin.taxi_driver_approved', $request->user(), $driver, [
            'before' => $before,
            'after' => $driver->status,
        ]);

        return back()->with('status', 'Driver approved. They can go online from the app.');
    }

    public function reject(Request $request, TaxiDriver $driver, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $before = $driver->status;

        $driver->forceFill([
            'status' => TaxiDriver::STATUS_REJECTED,
            'online' => false,
            'rejected_at' => now(),
            'rejection_reason' => $validated['reason'],
        ])->save();

        $audit->log('admin.taxi_driver_rejected', $request->user(), $driver, [
            'before' => $before,
            'reason' => $validated['reason'],
        ]);

        return back()->with('status', 'Driver application rejected.');
    }

    public function suspend(Request $request, TaxiDriver $driver, AuditLogger $audit): RedirectResponse
    {
        $driver->forceFill([
            'status' => TaxiDriver::STATUS_SUSPENDED,
            'online' => false,
            'suspended_at' => now(),
        ])->save();

        $audit->log('admin.taxi_driver_suspended', $request->user(), $driver, [
            'reason' => $request->input('reason'),
        ]);

        return back()->with('status', 'Driver suspended and taken offline.');
    }

    public function vehicleTypes(): View
    {
        $types = TaxiVehicleType::query()
            ->withCount([
                'drivers',
                'rides',
            ])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $types->each(function (TaxiVehicleType $type): void {
            $type->setAttribute('sample_fare_5km', $this->pricing->sampleFare($type, 5));
            $type->setAttribute('sample_fare_10km', $this->pricing->sampleFare($type, 10));
            $type->setAttribute('minimum_binds_km', $this->pricing->minimumFareDistanceKm($type));
        });

        return view('admin.taxi.vehicle-types', compact('types'));
    }

    public function pricingRules(): View
    {
        return view('admin.taxi.pricing-rules', [
            'sections' => TaxiPlatformSettings::sections(),
            'values' => $this->platformSettings->values(),
        ]);
    }

    public function updatePricingRules(Request $request, AuditLogger $audit): RedirectResponse
    {
        $rules = [];

        foreach (TaxiPlatformSettings::fields() as $key => $field) {
            $rules['settings.'.$key] = $field['rules'] ?? ['nullable'];
        }

        $validated = $request->validate($rules);
        $input = Arr::dot((array) ($validated['settings'] ?? []));

        $minimumSurge = (float) ($input['surge_min_multiplier'] ?? 1);
        $maximumSurge = (float) ($input['surge_max_multiplier'] ?? 1);

        if ($maximumSurge < $minimumSurge) {
            throw ValidationException::withMessages([
                'settings.surge_max_multiplier' => ['The maximum surge multiplier must be at least the minimum.'],
            ]);
        }

        $changed = $this->platformSettings->save($input);

        $audit->log('admin.taxi_pricing_rules_updated', $request->user(), null, [
            'fields' => $changed,
        ]);

        return redirect()
            ->route('admin.taxi.pricing-rules')
            ->with('status', 'Taxi pricing rules saved. New quotes use the new rules.');
    }

    public function fareCalculator(Request $request): View
    {
        $types = TaxiVehicleType::query()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $type = $types->isEmpty()
            ? null
            : ($types->firstWhere('id', (int) $request->query('vehicle_type_id')) ?? $types->first());

        $input = [
            'vehicle_type_id' => $type?->id,
            'distance_km' => (string) $request->query('distance_km', '5'),
            'duration_minutes' => (string) $request->query('duration_minutes', ''),
            'fare_mode' => (string) $request->query('fare_mode', ''),
            'surge' => (string) $request->query('surge', '1'),
            'at' => (string) $request->query('at', now()->format('Y-m-d\TH:i')),
            'offered_fare' => (string) $request->query('offered_fare', ''),
            'fixed_route_fare' => (string) $request->query('fixed_route_fare', ''),
            'has_luggage' => $request->boolean('has_luggage'),
        ];

        $result = null;
        $platformFee = 0;
        $driverEarnings = 0;
        $nightActive = false;
        $peakActive = false;
        $at = null;

        if ($type !== null && $request->filled('distance_km')) {
            $validated = $request->validate([
                'distance_km' => ['required', 'numeric', 'min:0.1', 'max:1000'],
                'duration_minutes' => ['nullable', 'integer', 'min:0', 'max:1440'],
                'fare_mode' => ['nullable', 'string', 'max:20'],
                'surge' => ['nullable', 'numeric', 'min:1', 'max:5'],
                'at' => ['nullable', 'date'],
                'offered_fare' => ['nullable', 'integer', 'min:0'],
                'fixed_route_fare' => ['nullable', 'integer', 'min:0'],
                'has_luggage' => ['nullable', 'boolean'],
            ]);

            $mode = (string) ($validated['fare_mode'] ?? '');
            $allowedModes = [...$type->fareModes(), TaxiVehicleType::MODE_ROUTE];
            $mode = in_array($mode, $allowedModes, true) ? $mode : $type->defaultFareMode();

            $distance = (float) $validated['distance_km'];
            $duration = isset($validated['duration_minutes']) && $validated['duration_minutes'] !== null
                ? (int) $validated['duration_minutes']
                : $this->pricing->durationMinutes($distance);
            $surge = isset($validated['surge']) && $validated['surge'] !== null
                ? max(1.0, (float) $validated['surge'])
                : 1.0;
            $at = ! empty($validated['at']) ? Carbon::parse($validated['at']) : now();

            $result = $this->pricing->calculate(
                $type,
                $distance,
                $duration,
                $mode,
                $surge,
                isset($validated['offered_fare']) ? (int) $validated['offered_fare'] : null,
                isset($validated['fixed_route_fare']) ? (int) $validated['fixed_route_fare'] : null,
                $at,
                $request->boolean('has_luggage'),
            );

            $platformFee = $this->pricing->platformFee($result['total_fare'], $type);
            $driverEarnings = max(0, $result['total_fare'] - $platformFee);
            $nightActive = $this->pricing->isNight($at);
            $peakActive = $this->pricing->isPeak($at);

            $input['fare_mode'] = $mode;
        }

        return view('admin.taxi.calculator', compact(
            'types',
            'type',
            'input',
            'result',
            'platformFee',
            'driverEarnings',
            'nightActive',
            'peakActive',
            'at',
        ));
    }

    public function editVehicleType(TaxiVehicleType $vehicleType): View
    {
        return view('admin.taxi.vehicle-type-form', compact('vehicleType'));
    }

    public function updateVehicleType(
        Request $request,
        TaxiVehicleType $vehicleType,
        AuditLogger $audit,
    ): RedirectResponse {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:255'],
            'capacity' => ['required', 'integer', 'min:1', 'max:20'],
            'base_fare' => ['required', 'integer', 'min:0'],
            'per_km_fare' => ['required', 'integer', 'min:0'],
            'kilometre_fare' => ['nullable', 'integer', 'min:0'],
            'per_minute_fare' => ['required', 'integer', 'min:0'],
            'minimum_fare' => ['required', 'integer', 'min:0'],
            'cancellation_fee' => ['required', 'integer', 'min:0'],
            'waiting_per_minute' => ['required', 'integer', 'min:0'],
            'long_distance_after_km' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'long_distance_per_km_fare' => ['nullable', 'integer', 'min:0'],
            'max_fare' => ['nullable', 'integer', 'min:0'],
            'peak_surcharge_bps' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'platform_fee_bps' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'fare_modes' => ['nullable', 'array'],
            'fare_modes.*' => ['string', 'in:'.implode(',', TaxiVehicleType::FARE_MODES)],
            'default_fare_mode' => ['nullable', 'string', 'in:'.implode(',', TaxiVehicleType::FARE_MODES)],
            'luggage_fee' => ['nullable', 'integer', 'min:0'],
            'night_surcharge_bps' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $fareModes = array_values(array_intersect(
            TaxiVehicleType::FARE_MODES,
            (array) ($validated['fare_modes'] ?? []),
        ));

        if ($fareModes === []) {
            $fareModes = [TaxiVehicleType::MODE_METERED];
        }

        $defaultMode = (string) ($validated['default_fare_mode'] ?? '');
        $defaultMode = in_array($defaultMode, $fareModes, true) ? $defaultMode : $fareModes[0];

        $minimumFare = (int) $validated['minimum_fare'];
        $maximumFare = (int) ($validated['max_fare'] ?? 0);
        $longDistanceAfterKm = (float) ($validated['long_distance_after_km'] ?? 0);
        $longDistanceRate = (int) ($validated['long_distance_per_km_fare'] ?? 0);

        if ($maximumFare > 0 && $maximumFare < $minimumFare) {
            throw ValidationException::withMessages([
                'max_fare' => ['The maximum fare cap must be at least the minimum fare.'],
            ]);
        }

        if ($longDistanceAfterKm > 0 && $longDistanceRate <= 0) {
            throw ValidationException::withMessages([
                'long_distance_per_km_fare' => ['Enter a long-distance rate when a distance threshold is set.'],
            ]);
        }

        $before = $vehicleType->only([
            'base_fare',
            'per_km_fare',
            'per_minute_fare',
            'minimum_fare',
            'max_fare',
            'is_active',
        ]);

        $vehicleType->forceFill([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'capacity' => (int) $validated['capacity'],
            'base_fare' => (int) $validated['base_fare'],
            'per_km_fare' => (int) $validated['per_km_fare'],
            'kilometre_fare' => isset($validated['kilometre_fare'])
                ? (int) $validated['kilometre_fare']
                : null,
            'per_minute_fare' => (int) $validated['per_minute_fare'],
            'minimum_fare' => (int) $validated['minimum_fare'],
            'cancellation_fee' => (int) $validated['cancellation_fee'],
            'waiting_per_minute' => (int) $validated['waiting_per_minute'],
            'long_distance_after_km' => round($longDistanceAfterKm, 2),
            'long_distance_per_km_fare' => $longDistanceRate,
            'max_fare' => $maximumFare,
            'peak_surcharge_bps' => isset($validated['peak_surcharge_bps'])
                ? (int) $validated['peak_surcharge_bps']
                : null,
            'platform_fee_bps' => isset($validated['platform_fee_bps'])
                ? (int) $validated['platform_fee_bps']
                : null,
            'fare_modes' => $fareModes,
            'default_fare_mode' => $defaultMode,
            'luggage_fee' => (int) ($validated['luggage_fee'] ?? 0),
            'night_surcharge_bps' => isset($validated['night_surcharge_bps'])
                ? (int) $validated['night_surcharge_bps']
                : null,
            'sort_order' => (int) ($validated['sort_order'] ?? $vehicleType->sort_order),
            'is_active' => $request->boolean('is_active'),
        ])->save();

        $audit->log('admin.taxi_vehicle_type_updated', $request->user(), $vehicleType, [
            'before' => $before,
            'after' => $vehicleType->only([
                'base_fare',
                'per_km_fare',
                'per_minute_fare',
                'minimum_fare',
                'max_fare',
                'is_active',
            ]),
        ]);

        return redirect()
            ->route('admin.taxi.vehicle-types')
            ->with('status', 'Fare settings updated. New quotes use the new rates.');
    }

    public function toggleVehicleType(
        Request $request,
        TaxiVehicleType $vehicleType,
        AuditLogger $audit,
    ): RedirectResponse {
        $vehicleType->forceFill(['is_active' => ! $vehicleType->is_active])->save();

        $audit->log('admin.taxi_vehicle_type_toggled', $request->user(), $vehicleType, [
            'is_active' => $vehicleType->is_active,
        ]);

        return back()->with('status', $vehicleType->is_active
            ? 'Vehicle type is now bookable.'
            : 'Vehicle type hidden from riders.');
    }
}
