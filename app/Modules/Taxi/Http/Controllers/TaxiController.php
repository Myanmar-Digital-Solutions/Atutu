<?php

namespace App\Modules\Taxi\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Taxi\Http\Resources\TaxiDriverResource;
use App\Modules\Taxi\Http\Resources\TaxiFixedRouteResource;
use App\Modules\Taxi\Http\Resources\TaxiQuoteResource;
use App\Modules\Taxi\Http\Resources\TaxiRideResource;
use App\Modules\Taxi\Http\Resources\TaxiSavedPlaceResource;
use App\Modules\Taxi\Http\Resources\TaxiTrackPointResource;
use App\Modules\Taxi\Http\Resources\TaxiVehicleTypeResource;
use App\Modules\Taxi\Models\TaxiFixedRoute;
use App\Modules\Taxi\Models\TaxiQuote;
use App\Modules\Taxi\Models\TaxiRide;
use App\Modules\Taxi\Models\TaxiRideCounter;
use App\Modules\Taxi\Models\TaxiRideTrackPoint;
use App\Modules\Taxi\Models\TaxiSavedPlace;
use App\Modules\Taxi\Models\TaxiVehicleType;
use App\Modules\Taxi\Services\TaxiDispatchService;
use App\Modules\Taxi\Services\TaxiInvoiceService;
use App\Modules\Taxi\Services\TaxiMeterService;
use App\Modules\Taxi\Services\TaxiPlaceService;
use App\Modules\Taxi\Services\TaxiRideService;
use App\Modules\Taxi\Services\TaxiRouteService;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TaxiController extends Controller
{
    public function meta(Request $request, WalletService $wallets): JsonResponse
    {
        $user = $request->user();

        $activeRide = TaxiRide::query()
            ->with(['rider', 'driver.user', 'driver.vehicleType', 'vehicleType', 'stops', 'counters'])
            ->where('rider_id', $user->id)
            ->active()
            ->latest('id')
            ->first();

        $driver = $user->taxiDriver()->with('vehicleType')->first();

        return response()->json([
            'enabled' => true,
            'currency' => (string) config('atutu.taxi.currency', 'MMK'),
            'vehicle_types' => TaxiVehicleTypeResource::collection(
                TaxiVehicleType::query()->active()->orderBy('sort_order')->orderBy('id')->get(),
            )->resolve($request),
            'payment_methods' => TaxiQuote::PAYMENT_METHODS,
            'wallet' => $wallets->summary($user),
            'active_ride' => $activeRide === null
                ? null
                : (new TaxiRideResource($activeRide))->resolve($request),
            'saved_places' => TaxiSavedPlaceResource::collection(
                TaxiSavedPlace::query()->where('user_id', $user->id)->orderBy('id')->get(),
            )->resolve($request),
            'driver' => $driver === null
                ? null
                : (new TaxiDriverResource($driver))->resolve($request),
            'map' => [
                'tile_url' => (string) config('atutu.taxi.map.tile_url'),
                'tile_attribution' => (string) config('atutu.taxi.map.tile_attribution'),
                'max_zoom' => (int) config('atutu.taxi.map.max_zoom', 19),
                'default' => [
                    'latitude' => (float) config('atutu.taxi.map.default_lat', 16.8409),
                    'longitude' => (float) config('atutu.taxi.map.default_lng', 96.1735),
                    'zoom' => (int) config('atutu.taxi.map.default_zoom', 13),
                ],
                'default_lat' => (float) config('atutu.taxi.map.default_lat', 16.8409),
                'default_lng' => (float) config('atutu.taxi.map.default_lng', 96.1735),
                'default_zoom' => (int) config('atutu.taxi.map.default_zoom', 13),
                'max_search_results' => (int) config('atutu.taxi.map.max_search_results', 8),
                'max_results' => (int) config('atutu.taxi.map.max_search_results', 8),
                'nearby_refresh_seconds' => max(5, (int) config('atutu.taxi.map.nearby_refresh_seconds', 10)),
                'nearby_freshness_minutes' => max(1, (int) config('atutu.taxi.map.nearby_freshness_minutes', 2)),
                'search_enabled' => (bool) config('atutu.taxi.map.geocoding.enabled', true),
                'geocoding_enabled' => (bool) config('atutu.taxi.map.geocoding.enabled', true),
                'routing_enabled' => (bool) config('atutu.taxi.map.routing.enabled', true),
                'traffic_enabled' => (bool) config('atutu.taxi.map.routing.traffic.enabled', true),
                'landmarks' => array_values((array) config('atutu.taxi.map.landmarks', [])),
            ],
            'config' => [
                'quote_ttl_seconds' => max(30, (int) config('atutu.taxi.quote_ttl_seconds', 180)),
                'search_ttl_seconds' => max(30, (int) config('atutu.taxi.search_ttl_seconds', 120)),
                'cancellation_grace_seconds' => max(0, (int) config('atutu.taxi.cancellation_grace_seconds', 120)),
                'waiting_grace_minutes' => max(0, (int) config('atutu.taxi.waiting_grace_minutes', 3)),
                'surge_enabled' => (bool) config('atutu.taxi.surge_enabled', true),
                'auto_approve_drivers' => (bool) config('atutu.taxi.auto_approve_drivers', false),
                'fare_modes' => (array) config('atutu.taxi.fare_modes', []),
                'max_stops' => max(0, (int) config('atutu.taxi.stops.max', 3)),
                'scheduled' => [
                    'min_lead_minutes' => max(0, (int) config('atutu.taxi.scheduled.min_lead_minutes', 30)),
                    'max_days' => max(1, (int) config('atutu.taxi.scheduled.max_days', 7)),
                ],
                'negotiation' => [
                    'counter_ttl_seconds' => max(15, (int) config('atutu.taxi.negotiation.counter_ttl_seconds', 60)),
                ],
                'extras' => [
                    'max_toll_fee' => max(0, (int) config('atutu.taxi.extras.max_toll_fee', 50000)),
                    'max_parking_fee' => max(0, (int) config('atutu.taxi.extras.max_parking_fee', 50000)),
                    'max_tip' => max(0, (int) config('atutu.taxi.extras.max_tip', 100000)),
                ],
                'no_show_grace_minutes' => max(0, (int) config('atutu.taxi.no_show_grace_minutes', 5)),
                'require_payment_reference' => (bool) config('atutu.taxi.require_payment_reference', false),
                'pickup_pin' => [
                    'enabled' => (bool) config('atutu.taxi.pickup_pin.enabled', true),
                    'length' => max(4, (int) config('atutu.taxi.pickup_pin.length', 4)),
                ],
                'preferences' => (array) config('atutu.taxi.preferences', []),
                'promotions_enabled' => (bool) config('atutu.taxi.promotions.enabled', true),
                'safety' => [
                    'max_contacts' => max(0, (int) config('atutu.taxi.safety.max_contacts', 5)),
                    'share_ttl_minutes' => max(5, (int) config('atutu.taxi.safety.share_ttl_minutes', 120)),
                    'share_max_hours' => max(1, (int) config('atutu.taxi.safety.share_max_hours', 24)),
                ],
                'issues' => [
                    'max_open_per_ride' => max(1, (int) config('atutu.taxi.issues.max_open_per_ride', 3)),
                ],
                'insights' => [
                    'radius_km' => max(1, (float) config('atutu.taxi.insights.radius_km', 8)),
                    'window_hours' => max(1, (int) config('atutu.taxi.insights.window_hours', 6)),
                ],
                'map' => [
                    'tile_url' => (string) config('atutu.taxi.map.tile_url'),
                    'tile_attribution' => (string) config('atutu.taxi.map.tile_attribution'),
                    'max_zoom' => max(1, (int) config('atutu.taxi.map.max_zoom', 19)),
                    'default' => [
                        'latitude' => (float) config('atutu.taxi.map.default_lat', 16.8409),
                        'longitude' => (float) config('atutu.taxi.map.default_lng', 96.1735),
                        'zoom' => max(1, (int) config('atutu.taxi.map.default_zoom', 13)),
                    ],
                    'search_enabled' => (bool) config('atutu.taxi.map.geocoding.enabled', true),
                    'max_results' => max(1, (int) config('atutu.taxi.map.max_search_results', 8)),
                    'nearby_refresh_seconds' => max(5, (int) config('atutu.taxi.map.nearby_refresh_seconds', 10)),
                    'nearby_freshness_minutes' => max(1, (int) config('atutu.taxi.map.nearby_freshness_minutes', 2)),
                    'landmarks' => array_values(array_map(
                        fn (array $landmark) => [
                            'id' => 'landmark-'.($landmark['key'] ?? md5((string) $landmark['label'])),
                            'label' => (string) ($landmark['label'] ?? $landmark['address']),
                            'address' => (string) ($landmark['address'] ?? $landmark['label']),
                            'latitude' => (float) $landmark['latitude'],
                            'longitude' => (float) $landmark['longitude'],
                            'source' => 'landmark',
                            'distance_km' => null,
                        ],
                        (array) config('atutu.taxi.map.landmarks', []),
                    )),
                ],
                'meter' => [
                    'enabled' => (bool) config('atutu.taxi.meter.enabled', true),
                    'ping_interval_seconds' => max(
                        3,
                        (int) config('atutu.taxi.meter.ping_interval_seconds', 10),
                    ),
                    'min_segment_meters' => (float) config('atutu.taxi.meter.min_segment_meters', 15),
                    'max_accuracy_meters' => (float) config('atutu.taxi.meter.max_accuracy_meters', 100),
                    'track_max_points' => (int) config('atutu.taxi.meter.max_track_points', 500),
                ],
            ],
        ]);
    }

    public function route(Request $request, TaxiRouteService $routes): JsonResponse
    {
        $maxStops = max(0, (int) config('atutu.taxi.stops.max', 3));

        $validated = $request->validate([
            'pickup_lat' => ['required', 'numeric', 'between:-90,90'],
            'pickup_lng' => ['required', 'numeric', 'between:-180,180'],
            'dropoff_lat' => ['required', 'numeric', 'between:-90,90'],
            'dropoff_lng' => ['required', 'numeric', 'between:-180,180'],
            'stops' => ['nullable', 'array', 'max:'.$maxStops],
            'stops.*.latitude' => ['required_with:stops', 'numeric', 'between:-90,90'],
            'stops.*.longitude' => ['required_with:stops', 'numeric', 'between:-180,180'],
        ]);

        $points = [
            ['latitude' => (float) $validated['pickup_lat'], 'longitude' => (float) $validated['pickup_lng']],
            ...array_map(
                fn (array $stop) => [
                    'latitude' => (float) $stop['latitude'],
                    'longitude' => (float) $stop['longitude'],
                ],
                array_values($validated['stops'] ?? []),
            ),
            ['latitude' => (float) $validated['dropoff_lat'], 'longitude' => (float) $validated['dropoff_lng']],
        ];

        return response()->json(['route' => $routes->route($points)]);
    }

    public function nearby(Request $request, TaxiRideService $rides): JsonResponse
    {
        $validated = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'vehicle_type_id' => ['nullable', 'integer', 'exists:taxi_vehicle_types,id'],
            'radius_km' => ['nullable', 'numeric', 'min:0.5', 'max:20'],
        ]);

        $drivers = $rides->nearbyDrivers(
            (float) $validated['latitude'],
            (float) $validated['longitude'],
            isset($validated['vehicle_type_id']) ? (int) $validated['vehicle_type_id'] : null,
            (float) ($validated['radius_km'] ?? 5),
        );

        // The newest heartbeat is the truthful "updated" moment for this map.
        $latest = collect($drivers)
            ->pluck('updated_at')
            ->filter()
            ->sort()
            ->last();

        return response()->json([
            'drivers' => $drivers,
            'count' => count($drivers),
            'updated_at' => $latest,
            'server_time' => now()->toIso8601String(),
            'refresh_seconds' => max(5, (int) config('atutu.taxi.map.nearby_refresh_seconds', 10)),
        ]);
    }

    public function placeSearch(
        Request $request,
        TaxiPlaceService $places,
    ): JsonResponse {
        $max = max(1, (int) config('atutu.taxi.map.max_search_results', 8));

        $validated = $request->validate([
            'q' => ['required', 'string', 'min:2', 'max:120'],
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.$max],
        ]);

        return response()->json([
            'data' => $places->search(
                $request->user(),
                $validated['q'],
                isset($validated['lat']) ? (float) $validated['lat'] : null,
                isset($validated['lng']) ? (float) $validated['lng'] : null,
                (int) ($validated['limit'] ?? $max),
            ),
        ]);
    }

    public function placeReverse(
        Request $request,
        TaxiPlaceService $places,
    ): JsonResponse {
        $validated = $request->validate([
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
        ]);

        return response()->json([
            'place' => $places->reverse(
                $request->user(),
                (float) $validated['lat'],
                (float) $validated['lng'],
            ),
        ]);
    }

    public function quote(
        Request $request,
        TaxiRideService $rides,
        WalletService $wallets,
    ): JsonResponse {
        $maxStops = max(0, (int) config('atutu.taxi.stops.max', 3));

        $validated = $request->validate([
            'vehicle_type_id' => ['required', 'integer', 'exists:taxi_vehicle_types,id'],
            'payment_method' => ['nullable', Rule::in(TaxiQuote::PAYMENT_METHODS)],
            'fare_mode' => ['nullable', Rule::in([
                ...TaxiVehicleType::FARE_MODES,
                TaxiVehicleType::MODE_ROUTE,
            ])],
            'pickup_lat' => ['required', 'numeric', 'between:-90,90'],
            'pickup_lng' => ['required', 'numeric', 'between:-180,180'],
            'pickup_address' => ['required', 'string', 'max:255'],
            'dropoff_lat' => ['required', 'numeric', 'between:-90,90'],
            'dropoff_lng' => ['required', 'numeric', 'between:-180,180'],
            'dropoff_address' => ['required', 'string', 'max:255'],
            'stops' => ['nullable', 'array', 'max:'.$maxStops],
            'stops.*.latitude' => ['required_with:stops', 'numeric', 'between:-90,90'],
            'stops.*.longitude' => ['required_with:stops', 'numeric', 'between:-180,180'],
            'stops.*.address' => ['required_with:stops', 'string', 'max:255'],
            'scheduled_at' => ['nullable', 'date'],
            'has_luggage' => ['nullable', 'boolean'],
            'offered_fare' => ['nullable', 'integer', 'min:1', 'max:10000000'],
            'promotion_code' => ['nullable', 'string', 'max:40'],
            'preferences' => ['nullable', 'array', 'max:8'],
            'preferences.*' => ['string', 'max:40'],
            'pickup_note' => ['nullable', 'string', 'max:160'],
        ]);

        $quote = $rides->quote($request->user(), $validated);
        $wallet = $wallets->summary($request->user());

        return response()->json([
            'quote' => (new TaxiQuoteResource($quote))->resolve($request),
            'fare_comparison' => $rides->fareComparison($validated),
            'wallet' => $wallet,
            'can_pay_wallet' => (int) $wallet['balance'] >= (int) $quote->total_fare,
        ], 201);
    }

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $limit = (int) ($validated['limit'] ?? config('atutu.taxi.history_limit', 50));

        $query = TaxiRide::query()
            ->with(['rider', 'driver.user', 'driver.vehicleType', 'vehicleType', 'stops', 'counters'])
            ->where('rider_id', $request->user()->id)
            ->orderByDesc('id');

        if (isset($validated['before_id'])) {
            $query->where('id', '<', (int) $validated['before_id']);
        }

        $rides = $query->limit($limit + 1)->get();
        $hasMore = $rides->count() > $limit;

        return response()->json([
            'data' => $rides
                ->take($limit)
                ->map(fn (TaxiRide $ride) => (new TaxiRideResource($ride))->resolve($request))
                ->values()
                ->all(),
            'has_more' => $hasMore,
        ]);
    }

    public function stats(Request $request): JsonResponse
    {
        $completed = TaxiRide::query()
            ->where('rider_id', $request->user()->id)
            ->completed();

        return response()->json([
            'stats' => [
                'lifetime' => $this->rideSummary(clone $completed),
                'today' => $this->rideSummary(
                    (clone $completed)->where('completed_at', '>=', now()->startOfDay()),
                ),
                'week' => $this->rideSummary(
                    (clone $completed)->where('completed_at', '>=', now()->startOfWeek()),
                ),
                'cancelled' => TaxiRide::query()
                    ->where('rider_id', $request->user()->id)
                    ->where('status', TaxiRide::STATUS_CANCELLED)
                    ->count(),
                'active' => TaxiRide::query()
                    ->where('rider_id', $request->user()->id)
                    ->active()
                    ->count(),
            ],
        ]);
    }

    /**
     * Kilometre and spend record for a rider's completed rides.
     *
     * @return array<string, mixed>
     */
    private function rideSummary(Builder $query): array
    {
        $rides = $query->get([
            'actual_distance_km',
            'distance_km',
            'fare_basis',
            'final_fare',
            'estimated_fare',
            'payment_method',
            'tracked_points',
        ]);

        $gpsBasis = ['metered', 'kilometre'];

        $distance = $rides->sum(fn (TaxiRide $ride) => in_array($ride->fare_basis, $gpsBasis, true)
            ? (float) $ride->actual_distance_km
            : (float) $ride->distance_km);
        $gpsDistance = $rides->sum(fn (TaxiRide $ride) => (float) ($ride->actual_distance_km ?? 0));
        $estimatedDistance = $rides->sum(fn (TaxiRide $ride) => (float) $ride->distance_km);
        $spend = (int) $rides->sum(fn (TaxiRide $ride) => $ride->final_fare ?? $ride->estimated_fare);
        $count = $rides->count();

        return [
            'rides' => $count,
            'distance_km' => round((float) $distance, 2),
            'gps_distance_km' => round((float) $gpsDistance, 2),
            'estimated_distance_km' => round((float) $estimatedDistance, 2),
            'spend' => $spend,
            'average_fare' => $count > 0 ? (int) round($spend / $count) : 0,
            'average_distance_km' => $count > 0 ? round((float) $distance / $count, 2) : 0.0,
            'gps_metered_rides' => $rides->whereIn('fare_basis', $gpsBasis)->count(),
            'cash_rides' => $rides->where('payment_method', 'cash')->count(),
            'wallet_rides' => $rides->where('payment_method', 'wallet')->count(),
            'currency' => (string) config('atutu.taxi.currency', 'MMK'),
        ];
    }

    public function active(Request $request, TaxiDispatchService $dispatch): JsonResponse
    {
        $ride = TaxiRide::query()
            ->with(['rider', 'driver.user', 'driver.vehicleType', 'vehicleType', 'stops', 'counters'])
            ->where('rider_id', $request->user()->id)
            ->active()
            ->latest('id')
            ->first();

        if ($ride !== null) {
            $ride = $dispatch->expireSearchIfDue($ride);
        }

        return response()->json([
            'ride' => $ride === null
                ? null
                : (new TaxiRideResource($ride))->resolve($request),
        ]);
    }

    public function store(
        Request $request,
        TaxiRideService $rides,
        WalletService $wallets,
    ): JsonResponse {
        $validated = $request->validate([
            'quote_id' => ['required', 'integer', 'exists:taxi_quotes,id'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $quote = TaxiQuote::query()
            ->with('vehicleType')
            ->where('user_id', $request->user()->id)
            ->findOrFail($validated['quote_id']);

        $ride = $rides->book($request->user(), $quote, $validated['notes'] ?? null);

        return response()->json([
            'ride' => (new TaxiRideResource($ride))->resolve($request),
            'wallet' => $wallets->summary($request->user()),
        ], 201);
    }

    public function show(Request $request, int $ride, TaxiDispatchService $dispatch): JsonResponse
    {
        $model = $dispatch->expireSearchIfDue($this->rideFor($request, $ride));
        $model->load([
            'trackPoints' => fn ($query) => $query
                ->latest('sequence')
                ->limit(max(50, (int) config('atutu.taxi.meter.max_track_points', 500))),
        ]);

        return response()->json([
            'ride' => (new TaxiRideResource($model))->resolve($request),
        ]);
    }

    public function receipt(Request $request, int $ride, TaxiInvoiceService $invoices): JsonResponse
    {
        $model = $this->rideFor($request, $ride);

        if (! $model->isCompleted() && ! $model->isCancelled()) {
            abort(422, 'A receipt is available once the ride has ended.');
        }

        $role = $invoices->roleFor($request->user(), $model) ?? TaxiInvoiceService::AUDIENCE_RIDER;

        return response()->json([
            'receipt' => $invoices->receipt($model, $role),
            'share' => $invoices->sharePayload($model),
        ]);
    }

    public function track(
        Request $request,
        int $ride,
        TaxiMeterService $meter,
    ): JsonResponse {
        $validated = $request->validate([
            'after_id' => ['nullable', 'integer', 'min:0'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ]);

        $model = $this->rideFor($request, $ride);
        $limit = min(
            1000,
            max(1, (int) ($validated['limit'] ?? config('atutu.taxi.meter.max_track_points', 500))),
        );

        $query = TaxiRideTrackPoint::query()->where('ride_id', $model->id);

        if (isset($validated['after_id'])) {
            $query->where('id', '>', (int) $validated['after_id']);
        }

        $points = $query->orderBy('sequence')->limit($limit + 1)->get();
        $hasMore = $points->count() > $limit;
        $points = $points->take($limit);

        $type = $model->relationLoaded('vehicleType')
            ? $model->vehicleType
            : $model->vehicleType()->first();

        $meterData = null;

        if ($model->status === TaxiRide::STATUS_IN_PROGRESS) {
            $meterData = $meter->snapshot($model, $type);
        } elseif ($model->status === TaxiRide::STATUS_COMPLETED) {
            $meterData = [
                'fare_basis' => $model->fare_basis ?? 'estimate',
                'distance_km' => $model->actual_distance_km,
                'estimated_distance_km' => (float) $model->distance_km,
                'duration_minutes' => $model->actual_duration_minutes,
                'estimated_duration_minutes' => (int) $model->duration_minutes,
                'tracked_points' => (int) $model->tracked_points,
                'billed_total' => (int) $model->final_fare,
                'currency' => (string) $model->currency,
            ];
        }

        return response()->json([
            'ride_id' => $model->id,
            'code' => $model->code,
            'status' => $model->status,
            'fare_basis' => $model->fare_basis,
            'meter' => $meterData,
            'points' => TaxiTrackPointResource::collection($points)->resolve($request),
            'has_more' => $hasMore,
        ]);
    }

    public function cancel(
        Request $request,
        int $ride,
        TaxiRideService $rides,
        WalletService $wallets,
    ): JsonResponse {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $model = $this->rideFor($request, $ride);
        $result = $rides->cancelByRider(
            $request->user(),
            $model,
            $validated['reason'] ?? null,
        );

        return response()->json([
            'ride' => (new TaxiRideResource($result['ride']))->resolve($request),
            'cancelled' => $result['cancelled'],
            'wallet' => $wallets->summary($request->user()),
        ]);
    }

    public function rate(Request $request, int $ride, TaxiRideService $rides): JsonResponse
    {
        $validated = $request->validate([
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'review' => ['nullable', 'string', 'max:500'],
        ]);

        $model = $this->rideFor($request, $ride);
        $model = $rides->rate(
            $request->user(),
            $model,
            (int) $validated['rating'],
            $validated['review'] ?? null,
        );

        return response()->json([
            'ride' => (new TaxiRideResource($model))->resolve($request),
        ]);
    }

    public function fixedRoutes(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'vehicle_type_id' => ['nullable', 'integer', 'exists:taxi_vehicle_types,id'],
            'pickup_lat' => ['nullable', 'numeric', 'between:-90,90'],
            'pickup_lng' => ['nullable', 'numeric', 'between:-180,180'],
            'dropoff_lat' => ['nullable', 'numeric', 'between:-90,90'],
            'dropoff_lng' => ['nullable', 'numeric', 'between:-180,180'],
        ]);

        $routes = TaxiFixedRoute::query()
            ->active()
            ->when(isset($validated['vehicle_type_id']), fn ($query) => $query
                ->where(fn ($query) => $query
                    ->whereNull('vehicle_type_id')
                    ->orWhere('vehicle_type_id', (int) $validated['vehicle_type_id'])))
            ->orderBy('sort_order')
            ->orderBy('fare')
            ->get();

        $hasTrip = isset(
            $validated['pickup_lat'],
            $validated['pickup_lng'],
            $validated['dropoff_lat'],
            $validated['dropoff_lng'],
        );

        if ($hasTrip) {
            $routes = $routes->filter(fn (TaxiFixedRoute $route) => $route->matches(
                (float) $validated['pickup_lat'],
                (float) $validated['pickup_lng'],
                (float) $validated['dropoff_lat'],
                (float) $validated['dropoff_lng'],
            ))->values();
        }

        return response()->json([
            'data' => TaxiFixedRouteResource::collection($routes)->resolve($request),
        ]);
    }

    public function updateOffer(
        Request $request,
        int $ride,
        TaxiRideService $rides,
    ): JsonResponse {
        $validated = $request->validate([
            'offered_fare' => ['required', 'integer', 'min:1', 'max:10000000'],
        ]);

        $model = $this->rideFor($request, $ride);
        $model = $rides->updateOffer($request->user(), $model, (int) $validated['offered_fare']);

        return response()->json([
            'ride' => (new TaxiRideResource($model))->resolve($request),
        ]);
    }

    public function acceptCounter(
        Request $request,
        int $counter,
        TaxiRideService $rides,
    ): JsonResponse {
        $model = TaxiRideCounter::query()->findOrFail($counter);
        $ride = $rides->acceptCounter($request->user(), $model);

        return response()->json([
            'ride' => (new TaxiRideResource($ride))->resolve($request),
        ]);
    }

    public function declineCounter(
        Request $request,
        int $counter,
        TaxiRideService $rides,
    ): JsonResponse {
        $model = TaxiRideCounter::query()->findOrFail($counter);
        $model = $rides->declineCounter($request->user(), $model);

        return response()->json([
            'counter' => $model->status,
            'counter_id' => $model->id,
        ]);
    }

    public function tip(Request $request, int $ride, TaxiRideService $rides): JsonResponse
    {
        $validated = $request->validate([
            'amount' => ['required', 'integer', 'min:1'],
        ]);

        $model = $this->rideFor($request, $ride);
        $model = $rides->tip($request->user(), $model, (int) $validated['amount']);

        return response()->json([
            'ride' => (new TaxiRideResource($model))->resolve($request),
        ]);
    }

    public function savedPlaces(Request $request): JsonResponse
    {
        return response()->json([
            'data' => TaxiSavedPlaceResource::collection(
                TaxiSavedPlace::query()
                    ->where('user_id', $request->user()->id)
                    ->orderBy('id')
                    ->get(),
            )->resolve($request),
        ]);
    }

    public function storeSavedPlace(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'label' => ['required', 'string', 'max:60'],
            'type' => ['nullable', Rule::in([
                TaxiSavedPlace::TYPE_HOME,
                TaxiSavedPlace::TYPE_WORK,
                TaxiSavedPlace::TYPE_CUSTOM,
            ])],
            'address' => ['required', 'string', 'max:255'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
        ]);

        $type = $validated['type'] ?? TaxiSavedPlace::TYPE_CUSTOM;

        $place = TaxiSavedPlace::query()
            ->where('user_id', $request->user()->id)
            ->where('type', $type)
            ->first();

        if ($place !== null && $type !== TaxiSavedPlace::TYPE_CUSTOM) {
            $place->forceFill([
                'label' => $validated['label'],
                'address' => $validated['address'],
                'latitude' => $validated['latitude'],
                'longitude' => $validated['longitude'],
            ])->save();
        } else {
            $count = TaxiSavedPlace::query()->where('user_id', $request->user()->id)->count();

            if ($count >= 20) {
                abort(422, 'You can save up to 20 places.');
            }

            $place = TaxiSavedPlace::query()->create([
                'user_id' => $request->user()->id,
                'label' => $validated['label'],
                'type' => $type,
                'address' => $validated['address'],
                'latitude' => $validated['latitude'],
                'longitude' => $validated['longitude'],
            ]);
        }

        return response()->json([
            'place' => (new TaxiSavedPlaceResource($place))->resolve($request),
        ], 201);
    }

    public function destroySavedPlace(Request $request, int $place): JsonResponse
    {
        $model = TaxiSavedPlace::query()
            ->where('user_id', $request->user()->id)
            ->findOrFail($place);

        $model->delete();

        return response()->json(['deleted' => true]);
    }

    private function rideFor(Request $request, int $id): TaxiRide
    {
        return TaxiRide::query()
            ->with([
                'rider',
                'driver.user',
                'driver.vehicleType',
                'vehicleType',
                'stops',
                'counters.driver.user',
                'fixedRoute',
                'events' => fn ($query) => $query->latest('id')->limit(30),
            ])
            ->where('id', $id)
            ->where(function ($query) use ($request) {
                $query->where('rider_id', $request->user()->id)
                    ->orWhereHas('driver', fn ($query) => $query
                        ->where('user_id', $request->user()->id));
            })
            ->firstOrFail();
    }
}
