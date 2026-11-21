<?php

namespace App\Modules\Delivery\Http\Controllers;

use App\Modules\Delivery\Http\Resources\DeliveryResource;
use App\Modules\Delivery\Models\CourierPartner;
use App\Modules\Delivery\Models\Delivery;
use App\Modules\Delivery\Services\CourierPartnerService;
use App\Modules\Delivery\Services\DeliveryService;
use App\Modules\Delivery\Services\WarehouseSlotService;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shared\Support\LocationResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DeliveryController extends Controller
{
    /**
     * Relations every shipper view needs to render the timeline, driver card,
     * proof gallery and live map in one round trip.
     *
     * @var list<string>
     */
    private const RELATIONS = ['events', 'driver', 'proofs', 'courierPartner', 'stops', 'warehouseSlot'];

    public function meta(
        Request $request,
        DeliveryService $deliveries,
        CourierPartnerService $partners,
    ): JsonResponse {
        $user = $request->user();
        $vendor = $user->vendor()->first();
        $partner = $partners->forUser($user);

        $active = Delivery::query()
            ->with(self::RELATIONS)
            ->where('user_id', $user->id)
            ->active()
            ->latest('id')
            ->get();

        $recent = Delivery::query()
            ->with(self::RELATIONS)
            ->where('user_id', $user->id)
            ->latest('id')
            ->limit(4)
            ->get();

        return response()->json([
            'couriers' => $deliveries->couriers(),
            'courier_partner' => [
                'eligible' => $vendor !== null && $vendor->isActive(),
                'has_profile' => $partner !== null,
                'status' => $partner?->status,
            ],
            'services' => $deliveries->services(),
            'parcel_types' => config('delivery.parcel_types', []),
            'sizes' => collect(config('delivery.sizes', []))
                ->map(fn (array $size, string $key) => ['key' => $key, ...$size])
                ->values(),
            'payment_methods' => config('delivery.payment_methods', []),
            'statuses' => Delivery::STATUSES,
            'receipt_statuses' => Delivery::RECEIPT_STATUSES,
            'receipt_conditions' => Delivery::RECEIPT_CONDITIONS,
            'policy' => [
                'rating_min' => (int) config('delivery.policy.rating_min', 1),
                'rating_max' => (int) config('delivery.policy.rating_max', 5),
                'reschedule_max_days' => (int) config('delivery.policy.reschedule_max_days', 30),
                'location_ping_seconds' => max(5, (int) config('delivery.tracking.ping_seconds', 15)),
                'location_stale_seconds' => max(30, (int) config('delivery.tracking.stale_after_seconds', 300)),
                'pod_max_photos' => (int) config('delivery.pod.max_photos', 8),
                'max_stops' => max(0, (int) config('delivery.limits.max_stops', 5)),
                'geofence_radius_m' => (int) config('delivery.geofence.radius_m', 300),
            ],
            'stats' => $deliveries->stats($user),
            'active' => DeliveryResource::collection($active)->resolve($request),
            'recent' => DeliveryResource::collection($recent)->resolve($request),
        ]);
    }

    public function quote(Request $request, DeliveryService $deliveries, LocationResolver $locations): JsonResponse
    {
        $validated = $this->withResolvedPickup($request, $request->validate($this->quoteRules()), $locations);

        return response()->json([
            'quote' => $deliveries->quote($validated),
        ]);
    }

    public function slots(Request $request, WarehouseSlotService $slots): JsonResponse
    {
        $validated = $request->validate([
            'courier_partner_id' => ['required', 'integer', 'min:1'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'days' => ['nullable', 'integer', 'min:1', 'max:14'],
        ]);

        $partner = CourierPartner::query()
            ->active()
            ->find((int) $validated['courier_partner_id']);

        if ($partner === null) {
            return response()->json([
                'message' => 'Choose an active courier partner.',
            ], 422);
        }

        return response()->json([
            'slots' => $slots->available($partner, $validated['date'] ?? null, $validated['days'] ?? null),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', Rule::in(array_keys(Delivery::STATUSES))],
        ]);

        $limit = (int) ($validated['limit'] ?? 20);
        $query = Delivery::query()
            ->with(self::RELATIONS)
            ->where('user_id', $request->user()->id)
            ->latest('id');

        if (isset($validated['before_id'])) {
            $query->where('id', '<', (int) $validated['before_id']);
        }

        if (isset($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        $rows = $query->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;
        $rows = $rows->take($limit);

        return response()->json([
            'data' => DeliveryResource::collection($rows)->resolve($request),
            'has_more' => $hasMore,
        ]);
    }

    public function store(Request $request, DeliveryService $deliveries, LocationResolver $locations): JsonResponse
    {
        $validated = $request->validate([
            ...$this->quoteRules(),
            'pickup_name' => ['required', 'string', 'max:120'],
            'pickup_phone' => ['required', 'string', 'max:32'],
            'pickup_address' => ['required', 'string', 'max:255'],
            'dropoff_name' => ['required', 'string', 'max:120'],
            'dropoff_phone' => ['required', 'string', 'max:32'],
            'dropoff_address' => ['required', 'string', 'max:255'],
            'parcel_type' => ['required', Rule::in(array_column(config('delivery.parcel_types', []), 'key'))],
            'declared_value' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'payment_method' => ['nullable', Rule::in(array_column(config('delivery.payment_methods', []), 'key'))],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $validated = $this->withResolvedPickup($request, $validated, $locations);

        $quote = $deliveries->quote($validated);
        $delivery = $deliveries->create($request->user(), $validated, $quote);

        return response()->json([
            'delivery' => (new DeliveryResource($delivery->load(self::RELATIONS)))->resolve($request),
        ], 201);
    }

    public function show(Request $request, Delivery $delivery): JsonResponse
    {
        $this->authorizeOwner($request, $delivery);

        return response()->json([
            'delivery' => (new DeliveryResource(
                $delivery->load([...self::RELATIONS, 'trackPoints'])
            ))->resolve($request),
        ]);
    }

    public function tracking(Request $request, Delivery $delivery): JsonResponse
    {
        $this->authorizeOwner($request, $delivery);

        $points = $delivery->trackPoints()->get();

        return response()->json([
            'delivery' => (new DeliveryResource(
                $delivery->load([...self::RELATIONS, 'trackPoints'])
            ))->resolve($request),
            'points' => $points->map(fn ($point) => [
                'latitude' => (float) $point->latitude,
                'longitude' => (float) $point->longitude,
                'recorded_at' => $point->recorded_at?->toIso8601String(),
            ])->values(),
            'server_time' => now()->toIso8601String(),
        ]);
    }

    public function cancel(Request $request, Delivery $delivery, DeliveryService $deliveries): JsonResponse
    {
        $this->authorizeOwner($request, $delivery);

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $delivery = $deliveries->cancel($delivery, $validated['reason'] ?? null, $request->user());

        return response()->json([
            'delivery' => (new DeliveryResource($delivery))->resolve($request),
        ]);
    }

    public function reschedule(Request $request, Delivery $delivery, DeliveryService $deliveries): JsonResponse
    {
        $this->authorizeOwner($request, $delivery);

        $validated = $request->validate([
            'estimated_delivery_at' => ['required', 'date', 'after:now'],
            'note' => ['nullable', 'string', 'max:255'],
            'warehouse_slot_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $delivery = $deliveries->reschedule($delivery, $request->user(), $validated);

        return response()->json([
            'delivery' => (new DeliveryResource($delivery))->resolve($request),
        ]);
    }

    public function rate(Request $request, Delivery $delivery, DeliveryService $deliveries): JsonResponse
    {
        $this->authorizeOwner($request, $delivery);

        $validated = $request->validate([
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $delivery = $deliveries->rate($delivery, $request->user(), (int) $validated['rating'], $validated['note'] ?? null);

        return response()->json([
            'delivery' => (new DeliveryResource($delivery))->resolve($request),
        ]);
    }

    public function receipt(Request $request, Delivery $delivery, DeliveryService $deliveries): JsonResponse
    {
        $this->authorizeOwner($request, $delivery);

        $validated = $request->validate([
            'condition' => ['required', Rule::in(array_keys(Delivery::RECEIPT_CONDITIONS))],
            'received_by' => ['nullable', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        $delivery = $deliveries->receipt($delivery, $request->user(), $validated);

        return response()->json([
            'delivery' => (new DeliveryResource($delivery->load(self::RELATIONS)))->resolve($request),
        ]);
    }

    public function track(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:24'],
        ]);

        $delivery = Delivery::query()
            ->with([...self::RELATIONS, 'trackPoints'])
            ->where('user_id', $request->user()->id)
            ->where('code', strtoupper(trim($validated['code'])))
            ->first();

        if ($delivery === null) {
            return response()->json([
                'message' => 'No delivery was found with that tracking code.',
            ], 404);
        }

        return response()->json([
            'delivery' => (new DeliveryResource($delivery))->resolve($request),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function quoteRules(): array
    {
        return [
            'courier_partner_id' => ['required', 'integer', 'min:1'],
            'service' => ['required', Rule::in(array_keys(config('delivery.services', [])))],
            'size' => ['required', Rule::in(array_keys(config('delivery.sizes', [])))],
            'weight_kg' => ['required', 'numeric', 'min:0.1', 'max:'.(float) config('delivery.max_weight_kg', 50)],
            'pickup_lat' => ['nullable', 'numeric', 'between:-90,90', 'required_with:pickup_lng'],
            'pickup_lng' => ['nullable', 'numeric', 'between:-180,180', 'required_with:pickup_lat'],
            'dropoff_lat' => ['nullable', 'numeric', 'between:-90,90', 'required_with:dropoff_lng'],
            'dropoff_lng' => ['nullable', 'numeric', 'between:-180,180', 'required_with:dropoff_lat'],
            'stops' => ['nullable', 'array', 'max:'.max(0, (int) config('delivery.limits.max_stops', 5))],
            'stops.*.name' => ['nullable', 'string', 'max:120'],
            'stops.*.phone' => ['nullable', 'string', 'max:32'],
            'stops.*.address' => ['required', 'string', 'max:255'],
            'stops.*.notes' => ['nullable', 'string', 'max:500'],
            'stops.*.latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:stops.*.longitude'],
            'stops.*.longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:stops.*.latitude'],
            'warehouse_slot_id' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /**
     * When the sender does not pin a pickup point, start from the location they
     * already carry (profile or a recent device ping). Without one the service
     * keeps its configured default distance.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function withResolvedPickup(Request $request, array $input, LocationResolver $locations): array
    {
        if (isset($input['pickup_lat']) || isset($input['pickup_lng'])) {
            return $input;
        }

        $context = $locations->resolve($request);

        if (! $context->isUserDerived() || ! $context->hasCoordinates()) {
            return $input;
        }

        $input['pickup_lat'] = $context->latitude;
        $input['pickup_lng'] = $context->longitude;

        return $input;
    }

    private function authorizeOwner(Request $request, Delivery $delivery): void
    {
        abort_unless((int) $delivery->user_id === (int) $request->user()->id, 404);
    }
}
