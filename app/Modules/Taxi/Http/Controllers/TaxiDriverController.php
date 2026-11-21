<?php

namespace App\Modules\Taxi\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Taxi\Http\Resources\TaxiDriverResource;
use App\Modules\Taxi\Http\Resources\TaxiOfferResource;
use App\Modules\Taxi\Http\Resources\TaxiRideCounterResource;
use App\Modules\Taxi\Http\Resources\TaxiRideResource;
use App\Modules\Taxi\Http\Resources\TaxiVehicleTypeResource;
use App\Modules\Taxi\Models\TaxiRide;
use App\Modules\Taxi\Models\TaxiRideOffer;
use App\Modules\Taxi\Models\TaxiRideStop;
use App\Modules\Taxi\Models\TaxiVehicleType;
use App\Modules\Taxi\Services\TaxiDriverService;
use App\Modules\Taxi\Services\TaxiInsightsService;
use App\Modules\Taxi\Services\TaxiMeterService;
use App\Modules\Taxi\Services\TaxiRideService;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TaxiDriverController extends Controller
{
    public function dashboard(
        Request $request,
        TaxiDriverService $drivers,
        WalletService $wallets,
    ): JsonResponse {
        $driver = $drivers->profile($request->user());
        $stats = $driver === null ? null : $drivers->stats($request->user());
        $offers = $driver === null ? collect() : $drivers->offers($request->user());
        $activeRide = $drivers->activeRide($request->user());

        return response()->json([
            'driver' => $driver === null
                ? null
                : (new TaxiDriverResource($driver))->resolve($request),
            'stats' => $stats,
            'offers' => TaxiOfferResource::collection($offers)->resolve($request),
            'active_ride' => $activeRide === null
                ? null
                : (new TaxiRideResource($activeRide))->resolve($request),
            'wallet' => $wallets->summary($request->user()),
            'vehicle_types' => TaxiVehicleTypeResource::collection(
                TaxiVehicleType::query()->active()->orderBy('sort_order')->orderBy('id')->get(),
            )->resolve($request),
            'config' => [
                'offer_ttl_seconds' => max(5, (int) config('atutu.taxi.offer_ttl_seconds', 25)),
                'location_ping_seconds' => max(
                    3,
                    (int) config('atutu.taxi.meter.ping_interval_seconds', 10),
                ),
                'meter_enabled' => (bool) config('atutu.taxi.meter.enabled', true),
                'pickup_pin_enabled' => (bool) config('atutu.taxi.pickup_pin.enabled', true),
                'cancellation_grace_seconds' => max(0, (int) config('atutu.taxi.cancellation_grace_seconds', 120)),
                'no_show_grace_minutes' => max(0, (int) config('atutu.taxi.no_show_grace_minutes', 5)),
                'counter_ttl_seconds' => max(15, (int) config('atutu.taxi.negotiation.counter_ttl_seconds', 60)),
                'destination_filter_radius_km' => max(0.5, (float) config('atutu.taxi.destination_filter_radius_km', 3)),
                'extras' => [
                    'max_toll_fee' => max(0, (int) config('atutu.taxi.extras.max_toll_fee', 50000)),
                    'max_parking_fee' => max(0, (int) config('atutu.taxi.extras.max_parking_fee', 50000)),
                ],
                'fare_modes' => (array) config('atutu.taxi.fare_modes', []),
            ],
        ]);
    }

    public function apply(Request $request, TaxiDriverService $drivers): JsonResponse
    {
        $validated = $request->validate($this->applicationRules());

        $driver = $drivers->apply($request->user(), $validated);

        return response()->json([
            'driver' => (new TaxiDriverResource($driver))->resolve($request),
        ], 201);
    }

    public function update(Request $request, TaxiDriverService $drivers): JsonResponse
    {
        $validated = $request->validate($this->applicationRules(sometimes: true));

        $driver = $drivers->update($request->user(), $validated);

        return response()->json([
            'driver' => (new TaxiDriverResource($driver))->resolve($request),
        ]);
    }

    public function status(Request $request, TaxiDriverService $drivers): JsonResponse
    {
        $validated = $request->validate([
            'online' => ['required', 'boolean'],
        ]);

        $driver = $drivers->setOnline($request->user(), (bool) $validated['online']);

        return response()->json([
            'driver' => (new TaxiDriverResource($driver))->resolve($request),
            'offers' => $driver->online
                ? TaxiOfferResource::collection($drivers->offers($request->user()))->resolve($request)
                : [],
        ]);
    }

    public function location(
        Request $request,
        TaxiDriverService $drivers,
        TaxiMeterService $meter,
    ): JsonResponse {
        $validated = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'heading' => ['nullable', 'numeric', 'between:0,360'],
            'accuracy' => ['nullable', 'numeric', 'between:0,1000'],
            'speed_kph' => ['nullable', 'numeric', 'between:0,300'],
        ]);

        $driver = $drivers->updateLocation($request->user(), $validated);

        $activeRide = TaxiRide::query()
            ->with(['rider', 'driver.user', 'driver.vehicleType', 'vehicleType', 'stops', 'counters'])
            ->where('driver_id', $driver->id)
            ->active()
            ->latest('id')
            ->first();

        return response()->json([
            'driver' => (new TaxiDriverResource($driver))->resolve($request),
            'offers' => TaxiOfferResource::collection($drivers->offers($request->user()))->resolve($request),
            'active_ride' => $activeRide === null
                ? null
                : (new TaxiRideResource($activeRide))->resolve($request),
            'meter' => $activeRide !== null && $activeRide->status === TaxiRide::STATUS_IN_PROGRESS
                ? $meter->snapshot($activeRide, $activeRide->vehicleType)
                : null,
        ]);
    }

    public function ping(
        Request $request,
        int $ride,
        TaxiRideService $rides,
        TaxiMeterService $meter,
    ): JsonResponse {
        $validated = $request->validate([
            'points' => ['nullable', 'array', 'min:1', 'max:50'],
            'points.*.latitude' => ['required_with:points', 'numeric', 'between:-90,90'],
            'points.*.longitude' => ['required_with:points', 'numeric', 'between:-180,180'],
            'points.*.heading' => ['nullable', 'numeric', 'between:0,360'],
            'points.*.speed_kph' => ['nullable', 'numeric', 'between:0,300'],
            'points.*.accuracy' => ['nullable', 'numeric', 'between:0,1000'],
            'points.*.recorded_at' => ['nullable', 'date'],
            'latitude' => ['required_without:points', 'numeric', 'between:-90,90'],
            'longitude' => ['required_without:points', 'numeric', 'between:-180,180'],
            'heading' => ['nullable', 'numeric', 'between:0,360'],
            'speed_kph' => ['nullable', 'numeric', 'between:0,300'],
            'accuracy' => ['nullable', 'numeric', 'between:0,1000'],
            'recorded_at' => ['nullable', 'date'],
        ]);

        if (isset($validated['points'])) {
            $points = $validated['points'];
        } else {
            $points = [array_filter([
                'latitude' => $validated['latitude'],
                'longitude' => $validated['longitude'],
                'heading' => $validated['heading'] ?? null,
                'speed_kph' => $validated['speed_kph'] ?? null,
                'accuracy' => $validated['accuracy'] ?? null,
                'recorded_at' => $validated['recorded_at'] ?? null,
            ], fn ($value) => $value !== null)];
        }

        $model = TaxiRide::query()->findOrFail($ride);
        $result = $rides->recordTrackPoints($request->user(), $model, $points);
        $fresh = $result['ride'];

        return response()->json([
            'accepted' => $result['accepted'],
            'ignored' => $result['ignored'],
            'meter' => $meter->snapshot($fresh, $fresh->vehicleType),
            'ride' => (new TaxiRideResource($fresh))->resolve($request),
        ]);
    }

    public function offers(Request $request, TaxiDriverService $drivers): JsonResponse
    {
        return response()->json([
            'data' => TaxiOfferResource::collection(
                $drivers->offers($request->user()),
            )->resolve($request),
        ]);
    }

    public function accept(
        Request $request,
        int $offer,
        TaxiRideService $rides,
    ): JsonResponse {
        $model = TaxiRideOffer::query()->findOrFail($offer);
        $ride = $rides->acceptOffer($request->user(), $model);

        return response()->json([
            'ride' => (new TaxiRideResource($ride))->resolve($request),
        ]);
    }

    public function decline(
        Request $request,
        int $offer,
        TaxiRideService $rides,
    ): JsonResponse {
        $model = TaxiRideOffer::query()->findOrFail($offer);
        $rides->declineOffer($request->user(), $model);

        return response()->json([
            'offer' => (new TaxiOfferResource($model))->resolve($request),
        ]);
    }

    public function activeRide(Request $request, TaxiDriverService $drivers): JsonResponse
    {
        $ride = $drivers->activeRide($request->user());

        return response()->json([
            'ride' => $ride === null
                ? null
                : (new TaxiRideResource($ride))->resolve($request),
        ]);
    }

    public function rides(Request $request, TaxiDriverService $drivers): JsonResponse
    {
        $validated = $request->validate([
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $driver = $drivers->requireProfile($request->user());
        $limit = (int) ($validated['limit'] ?? config('atutu.taxi.history_limit', 50));

        $query = TaxiRide::query()
            ->with(['rider', 'driver.user', 'driver.vehicleType', 'vehicleType', 'stops', 'counters'])
            ->where('driver_id', $driver->id)
            ->orderByDesc('id');

        if (isset($validated['before_id'])) {
            $query->where('id', '<', (int) $validated['before_id']);
        }

        $rides = $query->limit($limit + 1)->get();

        return response()->json([
            'data' => $rides
                ->take($limit)
                ->map(fn (TaxiRide $ride) => (new TaxiRideResource($ride))->resolve($request))
                ->values()
                ->all(),
            'has_more' => $rides->count() > $limit,
        ]);
    }

    public function stats(Request $request, TaxiDriverService $drivers): JsonResponse
    {
        return response()->json([
            'stats' => $drivers->stats($request->user()),
        ]);
    }

    public function metrics(
        Request $request,
        TaxiDriverService $drivers,
        TaxiInsightsService $insights,
    ): JsonResponse {
        $driver = $drivers->requireProfile($request->user());

        return response()->json([
            'metrics' => $insights->driverMetrics($driver),
        ]);
    }

    public function arrive(
        Request $request,
        int $ride,
        TaxiRideService $rides,
    ): JsonResponse {
        $model = TaxiRide::query()->findOrFail($ride);

        return response()->json([
            'ride' => (new TaxiRideResource($rides->arrive($request->user(), $model)))->resolve($request),
        ]);
    }

    public function start(
        Request $request,
        int $ride,
        TaxiRideService $rides,
    ): JsonResponse {
        $validated = $request->validate([
            'pin' => ['nullable', 'string', 'max:8'],
        ]);

        $model = TaxiRide::query()->findOrFail($ride);

        return response()->json([
            'ride' => (new TaxiRideResource(
                $rides->start($request->user(), $model, $validated['pin'] ?? null),
            ))->resolve($request),
        ]);
    }

    public function complete(
        Request $request,
        int $ride,
        TaxiRideService $rides,
        WalletService $wallets,
    ): JsonResponse {
        $validated = $request->validate([
            'toll_fee' => ['nullable', 'integer', 'min:0'],
            'parking_fee' => ['nullable', 'integer', 'min:0'],
            'payment_reference' => ['nullable', 'string', 'max:80'],
        ]);

        $model = TaxiRide::query()->findOrFail($ride);
        $model = $rides->complete(
            $request->user(),
            $model,
            (int) ($validated['toll_fee'] ?? 0),
            (int) ($validated['parking_fee'] ?? 0),
            $validated['payment_reference'] ?? null,
        );

        return response()->json([
            'ride' => (new TaxiRideResource($model))->resolve($request),
            'wallet' => $wallets->summary($request->user()),
        ]);
    }

    public function counter(
        Request $request,
        int $ride,
        TaxiRideService $rides,
    ): JsonResponse {
        $validated = $request->validate([
            'amount' => ['required', 'integer', 'min:1', 'max:10000000'],
        ]);

        $model = TaxiRide::query()->findOrFail($ride);
        $counter = $rides->counterOffer($request->user(), $model, (int) $validated['amount']);

        return response()->json([
            'counter' => (new TaxiRideCounterResource($counter))->resolve($request),
        ], 201);
    }

    public function updateStop(
        Request $request,
        int $ride,
        int $stop,
        TaxiRideService $rides,
    ): JsonResponse {
        $validated = $request->validate([
            'status' => ['required', 'in:arrived,completed,skipped'],
        ]);

        $model = TaxiRide::query()->findOrFail($ride);
        $stopModel = TaxiRideStop::query()->findOrFail($stop);
        $stopModel = $rides->updateStop(
            $request->user(),
            $model,
            $stopModel,
            (string) $validated['status'],
        );

        return response()->json([
            'stop' => [
                'id' => $stopModel->id,
                'sequence' => $stopModel->sequence,
                'status' => $stopModel->status,
                'arrived_at' => optional($stopModel->arrived_at)->toIso8601String(),
                'completed_at' => optional($stopModel->completed_at)->toIso8601String(),
            ],
        ]);
    }

    public function noShow(
        Request $request,
        int $ride,
        TaxiRideService $rides,
    ): JsonResponse {
        $model = TaxiRide::query()->findOrFail($ride);
        $model = $rides->noShow($request->user(), $model);

        return response()->json([
            'ride' => (new TaxiRideResource($model))->resolve($request),
        ]);
    }

    public function destination(
        Request $request,
        TaxiDriverService $drivers,
    ): JsonResponse {
        $validated = $request->validate([
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'address' => ['nullable', 'string', 'max:255'],
        ]);

        $driver = $drivers->setDestination(
            $request->user(),
            isset($validated['latitude'], $validated['longitude'])
                ? $validated
                : null,
        );

        return response()->json([
            'driver' => (new TaxiDriverResource($driver))->resolve($request),
        ]);
    }

    public function cancel(
        Request $request,
        int $ride,
        TaxiRideService $rides,
    ): JsonResponse {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $model = TaxiRide::query()->findOrFail($ride);
        $model = $rides->cancelByDriver($request->user(), $model, $validated['reason'] ?? null);

        return response()->json([
            'ride' => (new TaxiRideResource($model))->resolve($request),
        ]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    private function applicationRules(bool $sometimes = false): array
    {
        $prefix = $sometimes ? ['sometimes', 'required'] : ['required'];

        return [
            'vehicle_type_id' => [...$prefix, 'integer', 'exists:taxi_vehicle_types,id'],
            'vehicle_make' => [...$prefix, 'string', 'max:60'],
            'vehicle_model' => [...$prefix, 'string', 'max:60'],
            'vehicle_color' => [...$prefix, 'string', 'max:40'],
            'vehicle_year' => ['nullable', 'integer', 'between:1980,'.(now()->year + 1)],
            'plate_number' => [...$prefix, 'string', 'max:30'],
            'license_number' => [...$prefix, 'string', 'max:60'],
            'license_expiry' => ['nullable', 'date'],
            'nrc_number' => ['nullable', 'string', 'max:60'],
            'service_area' => ['nullable', 'string', 'max:120'],
        ];
    }
}
