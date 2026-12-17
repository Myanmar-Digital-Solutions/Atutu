<?php

namespace App\Modules\Taxi\Http\Controllers;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Taxi\Http\Resources\TaxiAdminDriverResource;
use App\Modules\Taxi\Http\Resources\TaxiFixedRouteResource;
use App\Modules\Taxi\Http\Resources\TaxiRideResource;
use App\Modules\Taxi\Http\Resources\TaxiVehicleTypeResource;
use App\Modules\Taxi\Models\TaxiDriver;
use App\Modules\Taxi\Models\TaxiFixedRoute;
use App\Modules\Taxi\Models\TaxiRide;
use App\Modules\Taxi\Models\TaxiVehicleType;
use App\Modules\Taxi\Services\TaxiDriverService;
use App\Modules\Taxi\Services\TaxiPlatformSettings;
use App\Modules\Taxi\Services\TaxiPricingService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TaxiAdminController extends Controller
{
    use InteractsWithAdminPanel;

    public function __construct(
        private readonly TaxiPlatformSettings $platformSettings,
        private readonly TaxiPricingService $pricing,
    ) {}

    public function overview(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $completed = TaxiRide::query()->where('status', TaxiRide::STATUS_COMPLETED);
        $today = (clone $completed)->where('completed_at', '>=', now()->startOfDay());

        $stats = [
            'drivers' => TaxiDriver::query()->count(),
            'approved' => TaxiDriver::query()->where('status', TaxiDriver::STATUS_APPROVED)->count(),
            'online' => TaxiDriver::query()
                ->where('status', TaxiDriver::STATUS_APPROVED)
                ->where('online', true)
                ->count(),
            'pending_drivers' => TaxiDriver::query()
                ->where('status', TaxiDriver::STATUS_PENDING)
                ->count(),
            'active_rides' => TaxiRide::query()->active()->count(),
            'searching' => TaxiRide::query()->where('status', TaxiRide::STATUS_SEARCHING)->count(),
            'scheduled' => TaxiRide::query()->where('status', TaxiRide::STATUS_SCHEDULED)->count(),
            'rides_today' => (clone $completed)->where('completed_at', '>=', now()->startOfDay())->count(),
            'gross_today' => (int) (clone $today)->sum('final_fare'),
            'commission_today' => (int) (clone $today)->sum('platform_fee'),
            'riders' => (int) TaxiRide::query()->distinct()->count('rider_id'),
            'completed_total' => (clone $completed)->count(),
            'gross_total' => (int) (clone $completed)->sum('final_fare'),
            'commission_total' => (int) (clone $completed)->sum('platform_fee'),
        ];

        $pendingDrivers = TaxiDriver::query()
            ->with(['user', 'vehicleType'])
            ->where('status', TaxiDriver::STATUS_PENDING)
            ->oldest('id')
            ->limit(5)
            ->get();

        $activeRides = TaxiRide::query()
            ->with(['rider', 'driver.user', 'vehicleType'])
            ->active()
            ->latest('id')
            ->limit(8)
            ->get();

        $recentRides = TaxiRide::query()
            ->with(['rider', 'driver.user', 'vehicleType'])
            ->latest('id')
            ->limit(8)
            ->get();

        return response()->json([
            'stats' => $stats,
            'series' => [
                'rides' => $this->dailySeries(
                    $request,
                    'taxi_rides',
                    'created_at',
                    'COUNT(*)',
                    14,
                ),
                'gross' => $this->dailySeries(
                    $request,
                    'taxi_rides',
                    'completed_at',
                    'COALESCE(SUM(final_fare), 0)',
                    14,
                    fn ($query) => $query->where('status', TaxiRide::STATUS_COMPLETED),
                ),
            ],
            'pending_drivers' => TaxiAdminDriverResource::collection($pendingDrivers)->resolve($request),
            'active_rides' => $activeRides
                ->map(fn (TaxiRide $ride) => (new TaxiRideResource($ride))->resolve($request))
                ->values()
                ->all(),
            'recent_rides' => $recentRides
                ->map(fn (TaxiRide $ride) => (new TaxiRideResource($ride))->resolve($request))
                ->values()
                ->all(),
        ]);
    }

    public function drivers(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(['all', ...TaxiDriver::STATUSES])],
            'q' => ['nullable', 'string', 'max:100'],
            'online' => ['nullable', 'boolean'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $limit = (int) ($validated['limit'] ?? 100);
        $status = $validated['status'] ?? 'all';
        $search = trim((string) ($validated['q'] ?? ''));

        $query = TaxiDriver::query()
            ->with(['user', 'vehicleType'])
            ->withCount(['rides as rides_count' => fn (Builder $query) => $query
                ->where('status', TaxiRide::STATUS_COMPLETED)])
            ->withSum(['rides as gross_total' => fn (Builder $query) => $query
                ->where('status', TaxiRide::STATUS_COMPLETED)], 'final_fare')
            ->withSum(['rides as net_total' => fn (Builder $query) => $query
                ->where('status', TaxiRide::STATUS_COMPLETED)], 'driver_earnings')
            ->withMax(['rides as last_ride_at' => fn (Builder $query) => $query
                ->where('status', TaxiRide::STATUS_COMPLETED)], 'completed_at')
            ->when(
                $status !== 'all',
                fn (Builder $query) => $query->where('status', $status),
            )
            ->when(
                array_key_exists('online', $validated),
                fn (Builder $query) => $query->where('online', (bool) $validated['online']),
            )
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('plate_number', 'like', '%'.$search.'%')
                        ->orWhere('license_number', 'like', '%'.$search.'%')
                        ->orWhereHas('user', function (Builder $user) use ($search): void {
                            $user->where('name', 'like', '%'.$search.'%')
                                ->orWhere(fn (Builder $user) => $user->matchingSearch($search));
                        });
                });
            })
            ->orderByRaw("case when status = 'pending' then 0 else 1 end")
            ->latest('id');

        $drivers = $query->paginate($limit)->withQueryString();

        return response()->json([
            'data' => TaxiAdminDriverResource::collection($drivers->getCollection())->resolve($request),
            'stats' => [
                'total' => TaxiDriver::query()->count(),
                'pending' => TaxiDriver::query()
                    ->where('status', TaxiDriver::STATUS_PENDING)
                    ->count(),
                'approved' => TaxiDriver::query()
                    ->where('status', TaxiDriver::STATUS_APPROVED)
                    ->count(),
                'online' => TaxiDriver::query()->where('online', true)->count(),
                'suspended' => TaxiDriver::query()
                    ->where('status', TaxiDriver::STATUS_SUSPENDED)
                    ->count(),
            ],
            'meta' => [
                'page' => $drivers->currentPage(),
                'limit' => $drivers->perPage(),
                'total' => $drivers->total(),
                'last_page' => $drivers->lastPage(),
            ],
        ]);
    }

    public function driver(
        Request $request,
        TaxiDriver $driver,
        TaxiDriverService $drivers,
    ): JsonResponse {
        $this->authorizeAdmin($request);

        $driver->load([
            'user',
            'vehicleType',
            'rides' => fn ($query) => $query
                ->with(['rider', 'vehicleType'])
                ->latest('id')
                ->limit(10),
        ]);
        $driver->loadCount(['rides as rides_count' => fn (Builder $query) => $query
            ->where('status', TaxiRide::STATUS_COMPLETED)]);
        $driver->loadSum(['rides as gross_total' => fn (Builder $query) => $query
            ->where('status', TaxiRide::STATUS_COMPLETED)], 'final_fare');
        $driver->loadSum(['rides as net_total' => fn (Builder $query) => $query
            ->where('status', TaxiRide::STATUS_COMPLETED)], 'driver_earnings');
        $driver->setAttribute('stats', $drivers->stats($driver->user));

        return response()->json([
            'driver' => (new TaxiAdminDriverResource($driver))->resolve($request),
            'recent_rides' => $driver->rides
                ->map(fn (TaxiRide $ride) => (new TaxiRideResource($ride))->resolve($request))
                ->values()
                ->all(),
        ]);
    }

    public function approveDriver(
        Request $request,
        TaxiDriver $driver,
        AuditLogger $audit,
    ): JsonResponse {
        $this->authorizeAdmin($request);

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
            'channel' => 'api',
        ]);

        return response()->json([
            'driver' => (new TaxiAdminDriverResource($driver->fresh()->load(['user', 'vehicleType'])))
                ->resolve($request),
        ]);
    }

    public function rejectDriver(
        Request $request,
        TaxiDriver $driver,
        AuditLogger $audit,
    ): JsonResponse {
        $this->authorizeAdmin($request);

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
            'channel' => 'api',
        ]);

        return response()->json([
            'driver' => (new TaxiAdminDriverResource($driver->fresh()->load(['user', 'vehicleType'])))
                ->resolve($request),
        ]);
    }

    public function suspendDriver(
        Request $request,
        TaxiDriver $driver,
        AuditLogger $audit,
    ): JsonResponse {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $driver->forceFill([
            'status' => TaxiDriver::STATUS_SUSPENDED,
            'online' => false,
            'suspended_at' => now(),
        ])->save();

        $audit->log('admin.taxi_driver_suspended', $request->user(), $driver, [
            'reason' => $validated['reason'] ?? null,
            'channel' => 'api',
        ]);

        return response()->json([
            'driver' => (new TaxiAdminDriverResource($driver->fresh()->load(['user', 'vehicleType'])))
                ->resolve($request),
        ]);
    }

    public function rides(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(['all', ...TaxiRide::STATUSES])],
            'q' => ['nullable', 'string', 'max:100'],
            'driver_id' => ['nullable', 'integer', 'min:1'],
            'rider_id' => ['nullable', 'integer', 'min:1'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $limit = (int) ($validated['limit'] ?? 100);
        $status = $validated['status'] ?? 'all';
        $search = trim((string) ($validated['q'] ?? ''));

        $base = TaxiRide::query()
            ->when(
                $status !== 'all',
                fn (Builder $query) => $query->where('status', $status),
            )
            ->when(
                isset($validated['driver_id']),
                fn (Builder $query) => $query->where('driver_id', (int) $validated['driver_id']),
            )
            ->when(
                isset($validated['rider_id']),
                fn (Builder $query) => $query->where('rider_id', (int) $validated['rider_id']),
            )
            ->when(
                isset($validated['from']),
                fn (Builder $query) => $query->where('created_at', '>=', $validated['from']),
            )
            ->when(
                isset($validated['to']),
                fn (Builder $query) => $query->where('created_at', '<=', $validated['to']),
            )
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('code', 'like', '%'.$search.'%')
                        ->orWhere('pickup_address', 'like', '%'.$search.'%')
                        ->orWhere('dropoff_address', 'like', '%'.$search.'%')
                        ->orWhereHas('rider', function (Builder $user) use ($search): void {
                            $user->where('name', 'like', '%'.$search.'%')
                                ->orWhere(fn (Builder $user) => $user->matchingSearch($search));
                        })
                        ->orWhereHas('driver.user', function (Builder $user) use ($search): void {
                            $user->where('name', 'like', '%'.$search.'%')
                                ->orWhere(fn (Builder $user) => $user->matchingSearch($search));
                        });
                });
            });

        $stats = [
            'total' => (clone $base)->count(),
            'completed' => (clone $base)->where('status', TaxiRide::STATUS_COMPLETED)->count(),
            'cancelled' => (clone $base)->where('status', TaxiRide::STATUS_CANCELLED)->count(),
            'active' => (clone $base)->active()->count(),
            'gross' => (int) (clone $base)->where('status', TaxiRide::STATUS_COMPLETED)->sum('final_fare'),
            'commission' => (int) (clone $base)->where('status', TaxiRide::STATUS_COMPLETED)->sum('platform_fee'),
        ];

        $rides = (clone $base)
            ->with(['rider', 'driver.user', 'vehicleType'])
            ->latest('id')
            ->paginate($limit)
            ->withQueryString();

        return response()->json([
            'data' => $rides->getCollection()
                ->map(fn (TaxiRide $ride) => (new TaxiRideResource($ride))->resolve($request))
                ->values()
                ->all(),
            'stats' => $stats,
            'meta' => [
                'page' => $rides->currentPage(),
                'limit' => $rides->perPage(),
                'total' => $rides->total(),
                'last_page' => $rides->lastPage(),
            ],
        ]);
    }

    public function ride(Request $request, TaxiRide $ride): JsonResponse
    {
        $this->authorizeAdmin($request);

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
            'trackPoints' => fn ($query) => $query->orderBy('sequence')->limit(300),
        ]);

        return response()->json([
            'ride' => (new TaxiRideResource($ride))->resolve($request),
        ]);
    }

    public function settlements(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'driver_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $limit = (int) ($validated['limit'] ?? 100);
        $page = max(1, (int) $request->query('page', 1));

        $base = $this->settlementQuery($validated);

        $totalDrivers = (int) DB::query()->fromSub(clone $base, 'settlements')->count();
        $rows = (clone $base)
            ->orderByDesc('gross')
            ->forPage($page, $limit)
            ->get();

        $drivers = TaxiDriver::query()
            ->with(['user', 'vehicleType'])
            ->whereIn('id', $rows->pluck('driver_id')->filter()->all())
            ->get()
            ->keyBy('id');

        [$from, $to] = $this->settlementPeriod($validated);

        $totals = DB::table('taxi_rides')
            ->where('status', TaxiRide::STATUS_COMPLETED)
            ->whereBetween('completed_at', [$from, $to])
            ->when(
                isset($validated['driver_id']),
                fn ($query) => $query->where('driver_id', (int) $validated['driver_id']),
            )
            ->selectRaw('COUNT(*) as rides')
            ->selectRaw('COALESCE(SUM(final_fare), 0) as gross')
            ->selectRaw('COALESCE(SUM(platform_fee), 0) as commission')
            ->selectRaw('COALESCE(SUM(driver_earnings), 0) as net')
            ->selectRaw('COALESCE(SUM(tip_amount), 0) as tips')
            ->first();

        return response()->json([
            'data' => $rows->map(function (object $row) use ($drivers): array {
                $driver = $drivers->get((int) $row->driver_id);
                $user = $driver?->user;

                return [
                    'driver_id' => (int) $row->driver_id,
                    'driver' => $driver === null ? null : [
                        'id' => $driver->id,
                        'name' => $user?->displayName(),
                        'phone' => $user?->phone,
                        'plate_number' => $driver->plate_number,
                        'vehicle_type' => $driver->vehicleType?->name,
                        'rating' => (float) $driver->rating_avg,
                    ],
                    'rides' => (int) $row->rides,
                    'gross' => (int) $row->gross,
                    'commission' => (int) $row->commission,
                    'net' => (int) $row->net,
                    'tips' => (int) $row->tips,
                    'cash' => (int) $row->cash,
                    'wallet' => (int) $row->wallet,
                    'mobile_money' => (int) $row->mobile_money,
                    'distance_km' => round((float) $row->distance_km, 2),
                    'average_fare' => (int) $row->rides > 0
                        ? (int) round((int) $row->gross / (int) $row->rides)
                        : 0,
                    'last_ride_at' => $row->last_ride_at,
                ];
            })->values()->all(),
            'totals' => [
                'drivers' => $totalDrivers,
                'rides' => (int) ($totals->rides ?? 0),
                'gross' => (int) ($totals->gross ?? 0),
                'commission' => (int) ($totals->commission ?? 0),
                'net' => (int) ($totals->net ?? 0),
                'tips' => (int) ($totals->tips ?? 0),
                'currency' => (string) config('atutu.taxi.currency', 'MMK'),
            ],
            'period' => [
                'from' => $from->toIso8601String(),
                'to' => $to->toIso8601String(),
            ],
            'meta' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $totalDrivers,
                'last_page' => (int) max(1, ceil($totalDrivers / $limit)),
            ],
        ]);
    }

    public function exportRides(Request $request, AuditLogger $audit): StreamedResponse
    {
        $this->authorizeAdmin($request);

        $rows = TaxiRide::query()
            ->with(['rider', 'driver.user', 'vehicleType'])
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
                $ride->fare_mode,
                $ride->distance_km,
                $ride->fare(),
                (int) $ride->platform_fee,
                (int) $ride->driver_earnings,
                $ride->currency,
                $ride->payment_method,
                $ride->status,
                $ride->completed_at?->toDateTimeString(),
            ]);

        $audit->log('admin.taxi_rides_exported', $request->user(), null, ['channel' => 'api']);

        return $this->csvDownload(
            'atutu-taxi-rides-'.now()->format('Ymd-His').'.csv',
            ['ID', 'Code', 'Requested', 'Rider', 'Rider phone', 'Driver', 'Plate', 'Pickup', 'Dropoff', 'Fare mode', 'Distance (km)', 'Fare', 'Commission', 'Driver earnings', 'Currency', 'Payment', 'Status', 'Completed'],
            $rows,
        );
    }

    public function exportSettlements(Request $request, AuditLogger $audit): StreamedResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'driver_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $rows = $this->settlementQuery($validated)
            ->orderByDesc('gross')
            ->get()
            ->map(fn (object $row) => [
                $row->driver_id,
                $row->driver_name,
                $row->plate_number,
                (int) $row->rides,
                (int) $row->gross,
                (int) $row->commission,
                (int) $row->net,
                (int) $row->tips,
                (int) $row->cash,
                (int) $row->wallet,
                (int) $row->mobile_money,
                round((float) $row->distance_km, 2),
                $row->last_ride_at,
            ]);

        $audit->log('admin.taxi_settlements_exported', $request->user(), null, [
            'from' => $validated['from'] ?? null,
            'to' => $validated['to'] ?? null,
            'channel' => 'api',
        ]);

        return $this->csvDownload(
            'atutu-taxi-settlements-'.now()->format('Ymd-His').'.csv',
            ['Driver ID', 'Driver', 'Plate', 'Rides', 'Gross', 'Commission', 'Driver earnings', 'Tips', 'Cash collected', 'Wallet fares', 'Mobile money', 'Distance (km)', 'Last ride'],
            $rows,
        );
    }

    public function vehicleTypes(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $types = TaxiVehicleType::query()
            ->withCount(['drivers', 'rides'])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return response()->json([
            'data' => $types->map(function (TaxiVehicleType $type) use ($request): array {
                return [
                    ...(new TaxiVehicleTypeResource($type))->resolve($request),
                    'drivers_count' => (int) $type->drivers_count,
                    'rides_count' => (int) $type->rides_count,
                    'sample_fare_5km' => $this->pricing->sampleFare($type, 5),
                    'sample_fare_10km' => $this->pricing->sampleFare($type, 10),
                    'minimum_binds_km' => $this->pricing->minimumFareDistanceKm($type),
                ];
            })->values()->all(),
            'currency' => (string) config('atutu.taxi.currency', 'MMK'),
        ]);
    }

    public function updateVehicleType(
        Request $request,
        TaxiVehicleType $vehicleType,
        AuditLogger $audit,
    ): JsonResponse {
        $this->authorizeAdmin($request);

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
        $fareModes = $fareModes === [] ? [TaxiVehicleType::MODE_METERED] : $fareModes;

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
            'minimum_fare' => $minimumFare,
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
            'channel' => 'api',
        ]);

        return response()->json([
            'vehicle_type' => (new TaxiVehicleTypeResource($vehicleType->fresh()))->resolve($request),
        ]);
    }

    public function toggleVehicleType(
        Request $request,
        TaxiVehicleType $vehicleType,
        AuditLogger $audit,
    ): JsonResponse {
        $this->authorizeAdmin($request);

        $vehicleType->forceFill(['is_active' => ! $vehicleType->is_active])->save();

        $audit->log('admin.taxi_vehicle_type_toggled', $request->user(), $vehicleType, [
            'is_active' => $vehicleType->is_active,
            'channel' => 'api',
        ]);

        return response()->json([
            'vehicle_type' => (new TaxiVehicleTypeResource($vehicleType))->resolve($request),
        ]);
    }

    public function fixedRoutes(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', Rule::in(['all', 'active', 'hidden'])],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $limit = (int) ($validated['limit'] ?? 100);
        $search = trim((string) ($validated['q'] ?? ''));
        $state = $validated['state'] ?? 'all';

        $routes = TaxiFixedRoute::query()
            ->with('vehicleType')
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('name', 'like', '%'.$search.'%')
                        ->orWhere('code', 'like', '%'.$search.'%')
                        ->orWhere('pickup_address', 'like', '%'.$search.'%')
                        ->orWhere('dropoff_address', 'like', '%'.$search.'%');
                });
            })
            ->when($state === 'active', fn (Builder $query) => $query->where('is_active', true))
            ->when($state === 'hidden', fn (Builder $query) => $query->where('is_active', false))
            ->orderBy('sort_order')
            ->orderBy('id')
            ->paginate($limit)
            ->withQueryString();

        return response()->json([
            'data' => TaxiFixedRouteResource::collection($routes->getCollection())->resolve($request),
            'stats' => [
                'routes' => TaxiFixedRoute::query()->count(),
                'active' => TaxiFixedRoute::query()->where('is_active', true)->count(),
                'average_fare' => (int) round((float) TaxiFixedRoute::query()->avg('fare')),
                'bidirectional' => TaxiFixedRoute::query()->where('bidirectional', true)->count(),
            ],
            'meta' => [
                'page' => $routes->currentPage(),
                'limit' => $routes->perPage(),
                'total' => $routes->total(),
                'last_page' => $routes->lastPage(),
            ],
        ]);
    }

    public function storeFixedRoute(Request $request, AuditLogger $audit): JsonResponse
    {
        $this->authorizeAdmin($request);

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
            'channel' => 'api',
        ]);

        return response()->json([
            'route' => (new TaxiFixedRouteResource($route->load('vehicleType')))->resolve($request),
        ], 201);
    }

    public function updateFixedRoute(
        Request $request,
        TaxiFixedRoute $fixedRoute,
        AuditLogger $audit,
    ): JsonResponse {
        $this->authorizeAdmin($request);

        $validated = $request->validate($this->fixedRouteRules());

        $before = $fixedRoute->only(['fare', 'is_active', 'bidirectional']);

        // A PATCH that does not mention a column leaves it alone. Reading the
        // flags straight off the request would turn an omitted checkbox into
        // "unchecked" and take a live route out of the rider's list.
        $fixedRoute->forceFill([
            ...$validated,
            'code' => $this->fixedRouteCode($validated['code'] ?? null, $validated['name'], $fixedRoute),
            'vehicle_type_id' => array_key_exists('vehicle_type_id', $validated)
                ? $validated['vehicle_type_id']
                : $fixedRoute->vehicle_type_id,
            'pickup_radius_m' => (int) ($validated['pickup_radius_m'] ?? $fixedRoute->pickup_radius_m ?? 1000),
            'dropoff_radius_m' => (int) ($validated['dropoff_radius_m'] ?? $fixedRoute->dropoff_radius_m ?? 1000),
            'bidirectional' => $request->has('bidirectional')
                ? $request->boolean('bidirectional')
                : (bool) $fixedRoute->bidirectional,
            'is_active' => $request->has('is_active')
                ? $request->boolean('is_active')
                : (bool) $fixedRoute->is_active,
            'sort_order' => (int) ($validated['sort_order'] ?? $fixedRoute->sort_order ?? 0),
        ])->save();

        $audit->log('admin.taxi_fixed_route_updated', $request->user(), $fixedRoute, [
            'before' => $before,
            'after' => $fixedRoute->only(['fare', 'is_active', 'bidirectional']),
            'channel' => 'api',
        ]);

        return response()->json([
            'route' => (new TaxiFixedRouteResource($fixedRoute->fresh()->load('vehicleType')))
                ->resolve($request),
        ]);
    }

    public function toggleFixedRoute(
        Request $request,
        TaxiFixedRoute $fixedRoute,
        AuditLogger $audit,
    ): JsonResponse {
        $this->authorizeAdmin($request);

        $fixedRoute->forceFill(['is_active' => ! $fixedRoute->is_active])->save();

        $audit->log('admin.taxi_fixed_route_toggled', $request->user(), $fixedRoute, [
            'is_active' => $fixedRoute->is_active,
            'channel' => 'api',
        ]);

        return response()->json([
            'route' => (new TaxiFixedRouteResource($fixedRoute->load('vehicleType')))->resolve($request),
        ]);
    }

    public function pricing(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        return response()->json([
            'sections' => TaxiPlatformSettings::sections(),
            'values' => $this->platformSettings->values(),
            'currency' => (string) config('atutu.taxi.currency', 'MMK'),
        ]);
    }

    public function updatePricing(Request $request, AuditLogger $audit): JsonResponse
    {
        $this->authorizeAdmin($request);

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
            'channel' => 'api',
        ]);

        return response()->json([
            'values' => $this->platformSettings->values(),
            'changed' => $changed,
        ]);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return \Illuminate\Database\Query\Builder
     */
    private function settlementQuery(array $filters)
    {
        [$from, $to] = $this->settlementPeriod($filters);

        return DB::table('taxi_rides')
            ->join('taxi_drivers', 'taxi_drivers.id', '=', 'taxi_rides.driver_id')
            ->join('users', 'users.id', '=', 'taxi_drivers.user_id')
            ->where('taxi_rides.status', TaxiRide::STATUS_COMPLETED)
            ->whereBetween('taxi_rides.completed_at', [$from, $to])
            ->when(
                isset($filters['driver_id']),
                fn ($query) => $query->where('taxi_rides.driver_id', (int) $filters['driver_id']),
            )
            ->groupBy('taxi_rides.driver_id')
            ->groupBy('users.name')
            ->groupBy('taxi_drivers.plate_number')
            ->selectRaw('taxi_rides.driver_id')
            ->selectRaw('COUNT(*) as rides')
            ->selectRaw('COALESCE(SUM(taxi_rides.final_fare), 0) as gross')
            ->selectRaw('COALESCE(SUM(taxi_rides.platform_fee), 0) as commission')
            ->selectRaw('COALESCE(SUM(taxi_rides.driver_earnings), 0) as net')
            ->selectRaw('COALESCE(SUM(taxi_rides.tip_amount), 0) as tips')
            ->selectRaw("COALESCE(SUM(CASE WHEN taxi_rides.payment_method = 'cash' THEN taxi_rides.final_fare ELSE 0 END), 0) as cash")
            ->selectRaw("COALESCE(SUM(CASE WHEN taxi_rides.payment_method = 'wallet' THEN taxi_rides.final_fare ELSE 0 END), 0) as wallet")
            ->selectRaw("COALESCE(SUM(CASE WHEN taxi_rides.payment_method IN ('kpay', 'wavepay', 'cbpay') THEN taxi_rides.final_fare ELSE 0 END), 0) as mobile_money")
            ->selectRaw("COALESCE(SUM(CASE WHEN taxi_rides.fare_basis IN ('metered', 'kilometre') THEN taxi_rides.actual_distance_km ELSE taxi_rides.distance_km END), 0) as distance_km")
            ->selectRaw('MAX(taxi_rides.completed_at) as last_ride_at')
            ->addSelect('users.name as driver_name')
            ->addSelect('taxi_drivers.plate_number');
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{0: Carbon, 1: Carbon}
     */
    private function settlementPeriod(array $filters): array
    {
        $from = isset($filters['from'])
            ? Carbon::parse($filters['from'])->startOfDay()
            : now()->subDays(29)->startOfDay();
        $to = isset($filters['to'])
            ? Carbon::parse($filters['to'])->endOfDay()
            : now()->endOfDay();

        if ($from->gt($to)) {
            [$from, $to] = [$to->copy()->startOfDay(), $from->copy()->endOfDay()];
        }

        return [$from, $to];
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
            'bidirectional' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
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
            ->when($ignore !== null, fn (Builder $query) => $query->whereKeyNot($ignore->id))
            ->exists()) {
            $candidate = $base.'-'.$suffix;
            $suffix++;
        }

        return $candidate;
    }

    private function authorizeAdmin(Request $request): void
    {
        abort_unless($request->user()?->isAdmin(), 403, 'admin_only');
    }
}
