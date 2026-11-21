<?php

namespace App\Modules\Delivery\Http\Controllers;

use App\Modules\Delivery\Http\Resources\DeliveryResource;
use App\Modules\Delivery\Models\CourierPartner;
use App\Modules\Delivery\Models\Delivery;
use App\Modules\Delivery\Models\DeliveryStop;
use App\Modules\Delivery\Services\DeliveryService;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class DeliveryPartnerController extends Controller
{
    /**
     * @var list<string>
     */
    private const RELATIONS = ['events', 'driver', 'proofs', 'courierPartner', 'stops', 'warehouseSlot'];

    public function dashboard(Request $request, DeliveryService $deliveries): JsonResponse
    {
        $user = $request->user();
        $partner = $deliveries->partnerForUser($user);

        if ($partner === null) {
            return response()->json([
                'partner' => null,
                'has_profile' => false,
                'stats' => $this->emptyStats(),
                'queue' => [],
                'active' => [],
                'recent' => [],
                'capacity' => $this->capacity(),
            ]);
        }

        $base = $this->baseQuery($partner, $user);

        return response()->json([
            'partner' => [
                'id' => $partner->id,
                'name' => $partner->name,
                'tagline' => $partner->tagline,
                'phone' => $partner->phone,
                'color' => $partner->color,
                'status' => $partner->status,
                'status_label' => $partner->statusLabel(),
                'active' => $partner->isActive(),
                'is_owner' => (int) $partner->user_id === (int) $user->id,
            ],
            'has_profile' => true,
            'stats' => $this->stats($partner, $user),
            'queue' => DeliveryResource::collection(
                (clone $base)->where('status', Delivery::STATUS_CONFIRMED)->latest('id')->limit(30)->get()
            )->resolve($request),
            'active' => DeliveryResource::collection(
                (clone $base)->active()->where('status', '!=', Delivery::STATUS_CONFIRMED)->latest('id')->get()
            )->resolve($request),
            'recent' => DeliveryResource::collection(
                (clone $base)->whereIn('status', [
                    Delivery::STATUS_DELIVERED,
                    Delivery::STATUS_FAILED,
                    Delivery::STATUS_CANCELLED,
                ])->latest('id')->limit(10)->get()
            )->resolve($request),
            'capacity' => $this->capacity(),
        ]);
    }

    public function jobs(Request $request, DeliveryService $deliveries): JsonResponse
    {
        $validated = $request->validate([
            'scope' => ['nullable', Rule::in(['queue', 'active', 'completed', 'all'])],
            'status' => ['nullable', Rule::in(array_keys(Delivery::STATUSES))],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
            'before_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $partner = $deliveries->partnerForUser($request->user());

        if ($partner === null) {
            abort(404, 'You do not have a courier partner profile yet.');
        }

        $query = $this->baseQuery($partner, $request->user())->latest('id');

        $scope = $validated['scope'] ?? 'all';

        match ($scope) {
            'queue' => $query->where('status', Delivery::STATUS_CONFIRMED),
            'active' => $query->whereIn('status', [
                Delivery::STATUS_ASSIGNED,
                Delivery::STATUS_PICKED_UP,
                Delivery::STATUS_IN_TRANSIT,
                Delivery::STATUS_OUT_FOR_DELIVERY,
            ]),
            'completed' => $query->whereIn('status', [
                Delivery::STATUS_DELIVERED,
                Delivery::STATUS_FAILED,
                Delivery::STATUS_CANCELLED,
            ]),
            default => null,
        };

        if (isset($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        if (isset($validated['before_id'])) {
            $query->where('id', '<', (int) $validated['before_id']);
        }

        $limit = (int) ($validated['limit'] ?? 20);
        $rows = $query->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;

        return response()->json([
            'data' => DeliveryResource::collection($rows->take($limit))->resolve($request),
            'has_more' => $hasMore,
        ]);
    }

    public function show(Request $request, Delivery $delivery, DeliveryService $deliveries): JsonResponse
    {
        $deliveries->partnerForDelivery($delivery, $request->user());

        return response()->json([
            'delivery' => (new DeliveryResource(
                $delivery->load([...self::RELATIONS, 'trackPoints'])
            ))->resolve($request),
        ]);
    }

    public function accept(Request $request, Delivery $delivery, DeliveryService $deliveries): JsonResponse
    {
        $deliveries->partnerForDelivery($delivery, $request->user());

        $validated = $request->validate([
            'driver_name' => ['nullable', 'string', 'max:120'],
            'driver_phone' => ['nullable', 'string', 'max:32'],
        ]);

        $delivery = $deliveries->accept($delivery, $request->user(), $validated);

        return $this->deliveryResponse($request, $delivery, 'Delivery accepted.');
    }

    public function reject(Request $request, Delivery $delivery, DeliveryService $deliveries): JsonResponse
    {
        $deliveries->partnerForDelivery($delivery, $request->user());

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $delivery = $deliveries->reject($delivery, $request->user(), $validated['reason']);

        return $this->deliveryResponse($request, $delivery, 'Delivery declined.');
    }

    public function pickup(Request $request, Delivery $delivery, DeliveryService $deliveries): JsonResponse
    {
        $deliveries->partnerForDelivery($delivery, $request->user());

        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:255'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
        ]);

        $delivery = $deliveries->pickup($delivery, $request->user(), $validated);

        return $this->deliveryResponse($request, $delivery, 'Parcel picked up.');
    }

    public function transit(Request $request, Delivery $delivery, DeliveryService $deliveries): JsonResponse
    {
        $deliveries->partnerForDelivery($delivery, $request->user());

        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $delivery = $deliveries->transit($delivery, $request->user(), $validated['note'] ?? null);

        return $this->deliveryResponse($request, $delivery, 'Parcel is in transit.');
    }

    public function arrive(Request $request, Delivery $delivery, DeliveryService $deliveries): JsonResponse
    {
        $deliveries->partnerForDelivery($delivery, $request->user());

        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $delivery = $deliveries->arrive($delivery, $request->user(), $validated['note'] ?? null);

        return $this->deliveryResponse($request, $delivery, 'Driver arrived at dropoff.');
    }

    public function delay(Request $request, Delivery $delivery, DeliveryService $deliveries): JsonResponse
    {
        $deliveries->partnerForDelivery($delivery, $request->user());

        $validated = $request->validate([
            'minutes' => ['required', 'integer', 'min:5', 'max:'.(int) config('delivery.policy.delay_max_minutes', 2880)],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $delivery = $deliveries->delay($delivery, $request->user(), (int) $validated['minutes'], $validated['note'] ?? null);

        return $this->deliveryResponse($request, $delivery, 'New ETA saved.');
    }

    public function deliver(Request $request, Delivery $delivery, DeliveryService $deliveries): JsonResponse
    {
        $deliveries->partnerForDelivery($delivery, $request->user());

        $photos = $request->file('photos', []);
        $photos = is_array($photos) ? array_values(array_filter($photos)) : [];

        $maxKb = max(1, (int) config('delivery.pod.max_kb', 5120));
        $mimes = implode(',', (array) config('delivery.pod.mimes', ['jpg', 'png']));

        $validated = $request->validate([
            'recipient_name' => ['required', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'photos' => ['nullable', 'array', 'max:'.(int) config('delivery.pod.max_photos', 8)],
            'photos.*' => ['file', 'mimes:'.$mimes, 'max:'.$maxKb],
            'signature' => ['nullable', 'file', 'mimes:'.$mimes, 'max:'.$maxKb],
        ]);

        $delivery = $deliveries->deliver(
            $delivery,
            $request->user(),
            $validated,
            $photos,
            $request->file('signature'),
        );

        return $this->deliveryResponse($request, $delivery, 'Delivery completed.');
    }

    public function fail(Request $request, Delivery $delivery, DeliveryService $deliveries): JsonResponse
    {
        $deliveries->partnerForDelivery($delivery, $request->user());

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
        ]);

        $delivery = $deliveries->fail(
            $delivery,
            $request->user(),
            $validated['reason'],
            isset($validated['latitude']) ? (float) $validated['latitude'] : null,
            isset($validated['longitude']) ? (float) $validated['longitude'] : null,
        );

        return $this->deliveryResponse($request, $delivery, 'Delivery marked as failed.');
    }

    public function stop(
        Request $request,
        Delivery $delivery,
        DeliveryStop $stop,
        DeliveryService $deliveries,
    ): JsonResponse {
        $deliveries->partnerForDelivery($delivery, $request->user());
        abort_unless((int) $stop->delivery_id === (int) $delivery->id, 404);

        $validated = $request->validate([
            'action' => ['required', Rule::in(['arrive', 'depart'])],
            'note' => ['nullable', 'string', 'max:255'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'client_id' => ['nullable', 'string', 'max:64'],
        ]);

        $delivery = $deliveries->updateStop(
            $delivery,
            $stop,
            $request->user(),
            $validated['action'],
            $validated,
            $validated['client_id'] ?? null,
        );

        return $this->deliveryResponse(
            $request,
            $delivery,
            $validated['action'] === 'arrive' ? 'Stop marked as reached.' : 'Stop completed.',
        );
    }

    /**
     * Offline driver mode: replay queued status updates and GPS pings in one
     * batch. Every item is independent, so one stale job cannot block the rest.
     */
    public function sync(Request $request, DeliveryService $deliveries): JsonResponse
    {
        $validated = $request->validate([
            'actions' => ['nullable', 'array', 'max:'.max(1, (int) config('delivery.limits.offline_actions', 50))],
            'actions.*.client_id' => ['required', 'string', 'max:64'],
            'actions.*.delivery_id' => ['required', 'integer', 'min:1'],
            'actions.*.action' => ['required', Rule::in([
                'accept',
                'reject',
                'pickup',
                'transit',
                'arrive',
                'delay',
                'fail',
                'stop_arrive',
                'stop_depart',
            ])],
            'actions.*.payload' => ['nullable', 'array'],
            'pings' => ['nullable', 'array', 'max:'.max(1, (int) config('delivery.limits.offline_pings', 100))],
            'pings.*.client_id' => ['required', 'string', 'max:64'],
            'pings.*.delivery_id' => ['required', 'integer', 'min:1'],
            'pings.*.latitude' => ['required', 'numeric', 'between:-90,90'],
            'pings.*.longitude' => ['required', 'numeric', 'between:-180,180'],
            'pings.*.accuracy' => ['nullable', 'numeric', 'between:0,1000'],
            'pings.*.heading' => ['nullable', 'numeric', 'between:0,360'],
            'pings.*.speed_kph' => ['nullable', 'numeric', 'between:0,300'],
            'pings.*.recorded_at' => ['nullable', 'date', 'before_or_equal:now'],
        ]);

        $user = $request->user();
        $results = [];

        foreach ((array) ($validated['actions'] ?? []) as $item) {
            $clientId = (string) $item['client_id'];

            try {
                $delivery = Delivery::query()->findOrFail((int) $item['delivery_id']);
                $deliveries->partnerForDelivery($delivery, $user);
                $delivery = $deliveries->syncAction(
                    $delivery,
                    $user,
                    (string) $item['action'],
                    (array) ($item['payload'] ?? []),
                    $clientId,
                );

                $results[] = [
                    'kind' => 'action',
                    'client_id' => $clientId,
                    'delivery_id' => $delivery->id,
                    'ok' => true,
                    'delivery' => (new DeliveryResource($delivery->load(self::RELATIONS)))->resolve($request),
                ];
            } catch (ModelNotFoundException) {
                $results[] = $this->syncFailure('action', $clientId, (int) $item['delivery_id'], 'This delivery no longer exists.');
            } catch (HttpExceptionInterface $exception) {
                $results[] = $this->syncFailure('action', $clientId, (int) $item['delivery_id'], $exception->getMessage());
            } catch (Throwable $exception) {
                report($exception);
                $results[] = $this->syncFailure('action', $clientId, (int) $item['delivery_id'], 'This action could not be applied.');
            }
        }

        foreach ((array) ($validated['pings'] ?? []) as $item) {
            $clientId = (string) $item['client_id'];

            try {
                $delivery = Delivery::query()->findOrFail((int) $item['delivery_id']);
                $deliveries->partnerForDelivery($delivery, $user);
                $point = $deliveries->ping($delivery, $user, $item);

                $results[] = [
                    'kind' => 'ping',
                    'client_id' => $clientId,
                    'delivery_id' => $delivery->id,
                    'ok' => true,
                    'point_id' => $point->id,
                ];
            } catch (ModelNotFoundException) {
                $results[] = $this->syncFailure('ping', $clientId, (int) $item['delivery_id'], 'This delivery no longer exists.');
            } catch (HttpExceptionInterface $exception) {
                $results[] = $this->syncFailure('ping', $clientId, (int) $item['delivery_id'], $exception->getMessage());
            } catch (Throwable $exception) {
                report($exception);
                $results[] = $this->syncFailure('ping', $clientId, (int) $item['delivery_id'], 'This location could not be saved.');
            }
        }

        return response()->json([
            'results' => $results,
            'server_time' => now()->toIso8601String(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function syncFailure(string $kind, string $clientId, int $deliveryId, string $message): array
    {
        return [
            'kind' => $kind,
            'client_id' => $clientId,
            'delivery_id' => $deliveryId,
            'ok' => false,
            'message' => $message,
        ];
    }

    public function location(Request $request, Delivery $delivery, DeliveryService $deliveries): JsonResponse
    {
        $deliveries->partnerForDelivery($delivery, $request->user());

        $validated = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'accuracy' => ['nullable', 'numeric', 'between:0,1000'],
            'heading' => ['nullable', 'numeric', 'between:0,360'],
            'speed_kph' => ['nullable', 'numeric', 'between:0,300'],
            'recorded_at' => ['nullable', 'date', 'before_or_equal:now'],
            'client_id' => ['nullable', 'string', 'max:64'],
        ]);

        $point = $deliveries->ping($delivery, $request->user(), $validated);

        return response()->json([
            'point' => [
                'id' => $point->id,
                'latitude' => (float) $point->latitude,
                'longitude' => (float) $point->longitude,
                'recorded_at' => $point->recorded_at?->toIso8601String(),
            ],
            'server_time' => now()->toIso8601String(),
        ]);
    }

    /**
     * Drivers see their own jobs plus the shared queue; the partner owner sees
     * everything booked with their profile.
     */
    private function baseQuery(CourierPartner $partner, User $user): Builder
    {
        $query = Delivery::query()
            ->with(self::RELATIONS)
            ->where('courier_partner_id', $partner->id);

        if ((int) $partner->user_id === (int) $user->id) {
            return $query;
        }

        return $query->where(function (Builder $query) use ($user): void {
            $query->where('driver_user_id', $user->id)
                ->orWhere(fn (Builder $queue) => $queue
                    ->whereNull('driver_user_id')
                    ->where('status', Delivery::STATUS_CONFIRMED));
        });
    }

    /**
     * Rows this user personally owns, used for stats so a driver is not paid
     * credit for the whole partner queue.
     */
    private function personalQuery(CourierPartner $partner, User $user): Builder
    {
        $query = Delivery::query()->where('courier_partner_id', $partner->id);

        if ((int) $partner->user_id !== (int) $user->id) {
            $query->where('driver_user_id', $user->id);
        }

        return $query;
    }

    /**
     * @return array<string, mixed>
     */
    private function stats(CourierPartner $partner, User $user): array
    {
        $base = fn () => $this->personalQuery($partner, $user);

        $delivered = $base()->where('status', Delivery::STATUS_DELIVERED);

        return [
            'queue' => $base()->where('status', Delivery::STATUS_CONFIRMED)->count(),
            'active' => $base()->whereIn('status', [
                Delivery::STATUS_ASSIGNED,
                Delivery::STATUS_PICKED_UP,
                Delivery::STATUS_IN_TRANSIT,
                Delivery::STATUS_OUT_FOR_DELIVERY,
            ])->count(),
            'delivered' => (clone $delivered)->count(),
            'delivered_today' => (clone $delivered)->where('delivered_at', '>=', now()->startOfDay())->count(),
            'failed' => $base()->where('status', Delivery::STATUS_FAILED)->count(),
            'cancelled' => $base()->where('status', Delivery::STATUS_CANCELLED)->count(),
            'earnings' => (int) (clone $delivered)->sum('fee'),
            'rating' => round((float) (clone $delivered)->whereNotNull('rating')->avg('rating'), 2),
            'rated' => (clone $delivered)->whereNotNull('rating')->count(),
            'currency' => (string) config('delivery.currency', 'MMK'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyStats(): array
    {
        return [
            'queue' => 0,
            'active' => 0,
            'delivered' => 0,
            'delivered_today' => 0,
            'failed' => 0,
            'cancelled' => 0,
            'earnings' => 0,
            'rating' => 0.0,
            'rated' => 0,
            'currency' => (string) config('delivery.currency', 'MMK'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function capacity(): array
    {
        return [
            'rating_min' => (int) config('delivery.policy.rating_min', 1),
            'rating_max' => (int) config('delivery.policy.rating_max', 5),
            'delay_max_minutes' => (int) config('delivery.policy.delay_max_minutes', 2880),
            'location_ping_seconds' => max(5, (int) config('delivery.tracking.ping_seconds', 15)),
            'pod_max_photos' => (int) config('delivery.pod.max_photos', 8),
            'pod_max_kb' => (int) config('delivery.pod.max_kb', 5120),
            'geofence_radius_m' => (int) config('delivery.geofence.radius_m', 300),
            'offline_actions' => (int) config('delivery.limits.offline_actions', 50),
            'offline_pings' => (int) config('delivery.limits.offline_pings', 100),
        ];
    }

    private function deliveryResponse(Request $request, Delivery $delivery, string $message): JsonResponse
    {
        return response()->json([
            'delivery' => (new DeliveryResource($delivery))->resolve($request),
            'message' => $message,
        ]);
    }
}
