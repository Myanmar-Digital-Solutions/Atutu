<?php

namespace App\Modules\Delivery\Services;

use App\Modules\Delivery\Events\DeliveryLocationUpdated;
use App\Modules\Delivery\Events\DeliveryUpdated;
use App\Modules\Delivery\Models\CourierPartner;
use App\Modules\Delivery\Models\Delivery;
use App\Modules\Delivery\Models\DeliveryEvent;
use App\Modules\Delivery\Models\DeliveryStop;
use App\Modules\Delivery\Models\DeliveryTrackPoint;
use App\Modules\Delivery\Support\DeliveryProofStorage;
use App\Modules\Memberships\Models\LoyaltyTransaction;
use App\Modules\Memberships\Services\LoyaltyService;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Shared\Http\Concerns\BroadcastsSafely;
use App\Modules\Shared\Support\GeoService;
use App\Modules\TripAlerts\Models\TripAlert;
use App\Modules\TripAlerts\Services\TripAlertService;
use App\Modules\Users\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class DeliveryService
{
    use BroadcastsSafely;

    public function __construct(
        private readonly GeoService $geo,
        private readonly NotificationService $notifications,
        private readonly DeliveryProofStorage $proofs,
        private readonly LoyaltyService $loyalty,
        private readonly WarehouseSlotService $slots,
        private readonly TripAlertService $tripAlerts,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function quote(array $input): array
    {
        $partner = $this->partner($input['courier_partner_id'] ?? null);
        $serviceKey = (string) ($input['service'] ?? 'standard');
        $service = $this->service($serviceKey);
        $sizeKey = (string) ($input['size'] ?? 'small');
        $size = $this->size($sizeKey);

        $weight = max(0.1, (float) ($input['weight_kg'] ?? 1));
        $distance = $this->distance($input);

        $billable = max(0, $weight - (float) config('delivery.free_weight_kg', 1));
        $weightFee = (int) round($billable * $partner->per_kg);
        $distanceFee = (int) round($distance * $partner->per_km);
        $sizeFee = (int) $size['surcharge'];

        $subtotal = $partner->base_fee + $weightFee + $distanceFee + $sizeFee;
        $multiplier = (float) $service['multiplier'];
        $step = max(1, (int) config('delivery.rounding_step', 100));
        $fee = (int) (ceil(($subtotal * $multiplier) / $step) * $step);
        $fee = $this->boundedFee($fee, $service);

        return [
            'courier_partner_id' => $partner->id,
            'courier' => $partner->displayKey(),
            'courier_name' => $partner->name,
            'service' => $serviceKey,
            'service_label' => $service['label'],
            'size' => $sizeKey,
            'size_label' => $size['label'],
            'weight_kg' => round($weight, 2),
            'distance_km' => round($distance, 1),
            'fee' => $fee,
            'currency' => (string) config('delivery.currency', 'MMK'),
            'eta_hours' => (int) $service['eta_hours'],
            'estimated_delivery_at' => now()->addHours((int) $service['eta_hours'])->toIso8601String(),
            'breakdown' => [
                ['key' => 'base', 'label' => 'Base fee', 'amount' => $partner->base_fee],
                ['key' => 'weight', 'label' => 'Weight', 'amount' => $weightFee],
                ['key' => 'distance', 'label' => 'Distance', 'amount' => $distanceFee],
                ['key' => 'size', 'label' => 'Parcel size', 'amount' => $sizeFee],
                ['key' => 'service', 'label' => $service['label'].' service', 'amount' => $fee - $subtotal],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function create(User $user, array $input, ?array $quote = null): Delivery
    {
        $quote ??= $this->quote($input);
        $partner = $this->partner($quote['courier_partner_id']);
        $paymentMethod = (string) ($input['payment_method'] ?? 'cash');
        $stops = array_values((array) ($input['stops'] ?? []));

        $delivery = DB::transaction(function () use ($user, $input, $quote, $partner, $paymentMethod, $stops) {
            $slot = isset($input['warehouse_slot_id']) && $input['warehouse_slot_id'] !== null
                ? $this->slots->book((int) $input['warehouse_slot_id'], $partner)
                : null;

            $delivery = Delivery::query()->create([
                'user_id' => $user->id,
                'courier_partner_id' => $quote['courier_partner_id'],
                'code' => $this->uniqueCode(),
                'courier' => $quote['courier'],
                'courier_name' => $quote['courier_name'],
                'service' => $quote['service'],
                'service_label' => $quote['service_label'],
                'status' => Delivery::STATUS_CONFIRMED,
                'pickup_name' => $input['pickup_name'],
                'pickup_phone' => $input['pickup_phone'],
                'pickup_address' => $input['pickup_address'],
                'pickup_lat' => $input['pickup_lat'] ?? null,
                'pickup_lng' => $input['pickup_lng'] ?? null,
                'dropoff_name' => $input['dropoff_name'],
                'dropoff_phone' => $input['dropoff_phone'],
                'dropoff_address' => $input['dropoff_address'],
                'dropoff_lat' => $input['dropoff_lat'] ?? null,
                'dropoff_lng' => $input['dropoff_lng'] ?? null,
                'parcel_type' => $input['parcel_type'],
                'size' => $quote['size'],
                'weight_kg' => $quote['weight_kg'],
                'declared_value' => (int) ($input['declared_value'] ?? 0),
                'distance_km' => $quote['distance_km'],
                'fee' => $quote['fee'],
                'currency' => $quote['currency'],
                'payment_method' => $paymentMethod,
                'cod_amount' => $paymentMethod === 'cod' ? (int) $quote['fee'] : null,
                'notes' => $input['notes'] ?? null,
                'estimated_delivery_at' => $quote['estimated_delivery_at'],
                'warehouse_slot_id' => $slot?->id,
            ]);

            foreach ($stops as $index => $stop) {
                $delivery->stops()->create([
                    'position' => $index + 1,
                    'name' => $stop['name'] ?? null,
                    'phone' => $stop['phone'] ?? null,
                    'address' => $stop['address'],
                    'lat' => $stop['latitude'] ?? null,
                    'lng' => $stop['longitude'] ?? null,
                    'notes' => $stop['notes'] ?? null,
                    'status' => DeliveryStop::STATUS_PENDING,
                ]);
            }

            $this->recordEvent(
                $delivery,
                Delivery::STATUS_CONFIRMED,
                'Booking confirmed',
                $quote['courier_name'].' will collect the parcel from '.$input['pickup_address'].'.'
                    .(count($stops) > 0 ? ' '.count($stops).' extra stop'.(count($stops) === 1 ? '' : 's').' on the route.' : ''),
                $user,
            );

            return $delivery->load('events', 'stops');
        });

        $this->notifyPartner($delivery, 'delivery.requested', 'New delivery request', sprintf(
            '%s → %s · %s',
            Str::limit($delivery->pickup_address, 60),
            Str::limit($delivery->dropoff_address, 60),
            $delivery->service_label,
        ));

        $this->broadcastDelivery($delivery->fresh(['events', 'courierPartner', 'proofs']));

        $this->tripAlerts->trackDelivery($delivery);

        return $delivery;
    }

    public function cancel(Delivery $delivery, ?string $reason = null, ?User $actor = null): Delivery
    {
        $delivery = DB::transaction(function () use ($delivery, $reason, $actor) {
            $locked = $this->lock($delivery);

            if (! $locked->canCancel()) {
                abort(422, 'This delivery can no longer be cancelled.');
            }

            $locked->forceFill([
                'status' => Delivery::STATUS_CANCELLED,
                'cancelled_at' => now(),
            ])->save();

            $this->slots->release($locked->warehouseSlot);
            $this->recordEvent($locked, Delivery::STATUS_CANCELLED, 'Delivery cancelled', $reason ?: 'Cancelled by the sender.', $actor);

            return $locked;
        });

        $this->notifyPartner($delivery, 'delivery.cancelled', 'Delivery cancelled', sprintf(
            'Delivery %s was cancelled by the sender.',
            $delivery->code,
        ));

        $this->broadcastDelivery($delivery->fresh(['events', 'driver', 'courierPartner', 'proofs']));

        $this->tripAlerts->cancelForSource(TripAlert::SOURCE_DELIVERY, (int) $delivery->id);

        return $delivery->fresh(['events']);
    }

    /**
     * @return array<string, mixed>
     */
    public function stats(User $user): array
    {
        $base = Delivery::query()->where('user_id', $user->id);

        return [
            'total' => (clone $base)->count(),
            'active' => (clone $base)->active()->count(),
            'delivered' => (clone $base)->where('status', Delivery::STATUS_DELIVERED)->count(),
            'cancelled' => (clone $base)->where('status', Delivery::STATUS_CANCELLED)->count(),
            'failed' => (clone $base)->where('status', Delivery::STATUS_FAILED)->count(),
            'spend' => (int) (clone $base)->where('status', Delivery::STATUS_DELIVERED)->sum('fee'),
            'rating' => (clone $base)->whereNotNull('rating')->avg('rating'),
            'currency' => (string) config('delivery.currency', 'MMK'),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function couriers(): array
    {
        return CourierPartner::query()
            ->active()
            ->orderBy('name')
            ->get()
            ->map(fn (CourierPartner $partner) => [
                'id' => $partner->id,
                'key' => $partner->displayKey(),
                'name' => $partner->name,
                'tagline' => $partner->tagline,
                'phone' => $partner->phone,
                'color' => $partner->color,
                'base_fee' => $partner->base_fee,
            ])
            ->all();
    }

    /**
     * @return list<array{key: string, label: string, eta_hours: int}>
     */
    public function services(): array
    {
        $services = [];

        foreach ((array) config('delivery.services', []) as $key => $service) {
            $services[] = [
                'key' => (string) $key,
                'label' => (string) $service['label'],
                'eta_hours' => (int) $service['eta_hours'],
            ];
        }

        return $services;
    }

    public function partnerForUser(User $user): ?CourierPartner
    {
        return CourierPartner::query()->where('user_id', $user->id)->first();
    }

    /**
     * Resolve the partner that may act on a delivery, and prove the actor is
     * on its crew. Driver checks keep staff accounts usable once assigned.
     */
    public function partnerForDelivery(Delivery $delivery, User $user): CourierPartner
    {
        $partner = $this->partnerForUser($user);

        abort_unless($partner !== null, 403, 'Only the booked courier partner can update this delivery.');
        abort_unless((int) $partner->id === (int) $delivery->courier_partner_id, 404);
        abort_unless($partner->isActive(), 422, 'Your courier partner profile is not accepting deliveries.');

        $isOwner = (int) $partner->user_id === (int) $user->id;
        $isDriver = (int) $delivery->driver_user_id === (int) $user->id;

        abort_unless($isOwner || $isDriver, 403, 'You are not assigned to this delivery.');

        return $partner;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function accept(Delivery $delivery, User $actor, array $input = [], ?string $clientId = null): Delivery
    {
        $delivery = DB::transaction(function () use ($delivery, $actor, $input, $clientId) {
            $locked = $this->lock($delivery);
            $this->assertStatus($locked, [Delivery::STATUS_CONFIRMED]);

            $locked->forceFill([
                'driver_user_id' => $actor->id,
                'driver_name' => $input['driver_name'] ?? $actor->displayName(),
                'driver_phone' => $input['driver_phone'] ?? $actor->phone,
                'status' => Delivery::STATUS_ASSIGNED,
                'accepted_at' => now(),
            ])->save();

            $this->recordEvent($locked, Delivery::STATUS_ASSIGNED, 'Courier accepted', sprintf(
                '%s will collect the parcel.',
                $locked->driver_name ?: 'The courier',
            ), $actor, null, null, $clientId);

            return $locked;
        });

        $this->notifyShipper($delivery, 'delivery.assigned', 'Courier assigned', sprintf(
            '%s accepted delivery %s. ETA %s.',
            $delivery->driver_name ?: $delivery->courier_name,
            $delivery->code,
            $delivery->estimated_delivery_at?->format('M j, H:i') ?? 'soon',
        ), ['driver_user_id' => $delivery->driver_user_id]);

        $this->broadcastDelivery($delivery->fresh(['events', 'driver', 'courierPartner', 'proofs']));

        return $delivery->fresh(['events', 'driver', 'courierPartner', 'proofs']);
    }

    public function reject(Delivery $delivery, User $actor, string $reason, ?string $clientId = null): Delivery
    {
        $delivery = DB::transaction(function () use ($delivery, $actor, $reason, $clientId) {
            $locked = $this->lock($delivery);
            $this->assertStatus($locked, [Delivery::STATUS_CONFIRMED, Delivery::STATUS_ASSIGNED]);

            $locked->forceFill([
                'driver_user_id' => null,
                'driver_name' => null,
                'driver_phone' => null,
                'accepted_at' => null,
                'status' => Delivery::STATUS_CONFIRMED,
            ])->save();

            $this->recordEvent($locked, Delivery::STATUS_CONFIRMED, 'Courier declined', $reason, $actor, null, null, $clientId);

            return $locked;
        });

        $this->notifyShipper($delivery, 'delivery.declined', 'Courier unavailable', sprintf(
            'The courier declined delivery %s. We are assigning another driver.',
            $delivery->code,
        ));

        $this->notifyPartner($delivery, 'delivery.reassign', 'Reassign this delivery', sprintf(
            'Delivery %s needs another driver. Reason: %s',
            $delivery->code,
            $reason,
        ), $actor->id);

        $this->broadcastDelivery($delivery->fresh(['events', 'driver', 'courierPartner', 'proofs']));

        return $delivery->fresh(['events', 'driver', 'courierPartner', 'proofs']);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function pickup(Delivery $delivery, User $actor, array $input = [], ?string $clientId = null): Delivery
    {
        $delivery = DB::transaction(function () use ($delivery, $actor, $input, $clientId) {
            $locked = $this->lock($delivery);
            $this->assertStatus($locked, [Delivery::STATUS_ASSIGNED]);

            $locked->forceFill([
                'status' => Delivery::STATUS_PICKED_UP,
                'picked_up_at' => now(),
            ])->save();

            $this->recordEvent(
                $locked,
                Delivery::STATUS_PICKED_UP,
                'Parcel picked up',
                $input['note'] ?? 'Collected from '.$locked->pickup_address.'.',
                $actor,
                $input['latitude'] ?? null,
                $input['longitude'] ?? null,
                $clientId,
            );

            return $locked;
        });

        $this->notifyShipper($delivery, 'delivery.picked_up', 'Parcel picked up', sprintf(
            'Delivery %s was collected and is on the way.',
            $delivery->code,
        ));

        $this->broadcastDelivery($delivery->fresh(['events', 'driver', 'courierPartner', 'proofs']));

        return $delivery->fresh(['events', 'driver', 'courierPartner', 'proofs']);
    }

    public function transit(Delivery $delivery, User $actor, ?string $note = null, ?string $clientId = null): Delivery
    {
        $delivery = DB::transaction(function () use ($delivery, $actor, $note, $clientId) {
            $locked = $this->lock($delivery);
            $this->assertStatus($locked, [Delivery::STATUS_PICKED_UP]);

            $locked->forceFill([
                'status' => Delivery::STATUS_IN_TRANSIT,
                'in_transit_at' => now(),
            ])->save();

            $this->recordEvent($locked, Delivery::STATUS_IN_TRANSIT, 'In transit', $note ?: 'The parcel left the pickup point.', $actor, null, null, $clientId);

            return $locked;
        });

        $this->notifyShipper($delivery, 'delivery.in_transit', 'Parcel in transit', sprintf(
            'Delivery %s is on the way to %s.',
            $delivery->code,
            Str::limit($delivery->dropoff_address, 60),
        ));

        $this->broadcastDelivery($delivery->fresh(['events', 'driver', 'courierPartner', 'proofs']));

        return $delivery->fresh(['events', 'driver', 'courierPartner', 'proofs']);
    }

    public function arrive(Delivery $delivery, User $actor, ?string $note = null, ?string $clientId = null): Delivery
    {
        $delivery = DB::transaction(function () use ($delivery, $actor, $note, $clientId) {
            $locked = $this->lock($delivery);
            $this->assertStatus($locked, [Delivery::STATUS_PICKED_UP, Delivery::STATUS_IN_TRANSIT]);

            $locked->forceFill([
                'status' => Delivery::STATUS_OUT_FOR_DELIVERY,
                'arrived_at' => $locked->arrived_at ?? now(),
            ])->save();

            $this->recordEvent($locked, Delivery::STATUS_OUT_FOR_DELIVERY, 'Out for delivery', $note ?: 'The driver reached the dropoff area.', $actor, null, null, $clientId);

            return $locked;
        });

        $this->notifyShipper($delivery, 'delivery.arriving', 'Courier is nearby', sprintf(
            'Delivery %s is arriving at %s.',
            $delivery->code,
            Str::limit($delivery->dropoff_address, 60),
        ));

        $this->broadcastDelivery($delivery->fresh(['events', 'driver', 'courierPartner', 'proofs']));

        return $delivery->fresh(['events', 'driver', 'courierPartner', 'proofs']);
    }

    public function delay(Delivery $delivery, User $actor, int $minutes, ?string $note = null, ?string $clientId = null): Delivery
    {
        $delivery = DB::transaction(function () use ($delivery, $actor, $minutes, $note, $clientId) {
            $locked = $this->lock($delivery);
            $this->assertStatus($locked, Delivery::TRACKABLE_STATUSES);

            $base = $locked->estimated_delivery_at !== null && $locked->estimated_delivery_at->isFuture()
                ? $locked->estimated_delivery_at->copy()
                : now();

            $locked->forceFill([
                'delayed_at' => now(),
                'estimated_delivery_at' => $base->addMinutes($minutes),
            ])->save();

            $this->recordEvent($locked, Delivery::EVENT_DELAYED, 'Delivery delayed', sprintf(
                'New ETA %s%s',
                $locked->estimated_delivery_at->format('M j, H:i'),
                $note ? ' · '.$note : '',
            ), $actor, null, null, $clientId);

            return $locked;
        });

        $this->notifyShipper($delivery, 'delivery.delayed', 'Delivery delayed', sprintf(
            'Delivery %s is delayed by about %d minutes. New ETA %s.',
            $delivery->code,
            $minutes,
            $delivery->estimated_delivery_at?->format('M j, H:i') ?? '—',
        ));

        $this->broadcastDelivery($delivery->fresh(['events', 'driver', 'courierPartner', 'proofs']));

        return $delivery->fresh(['events', 'driver', 'courierPartner', 'proofs']);
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<UploadedFile>  $photos
     */
    public function deliver(Delivery $delivery, User $actor, array $input, array $photos = [], ?UploadedFile $signature = null): Delivery
    {
        $maxPhotos = max(0, (int) config('delivery.pod.max_photos', 8));
        $stored = [];

        try {
            $delivery = DB::transaction(function () use ($delivery, $actor, $input, $photos, $signature, $maxPhotos, &$stored) {
                $locked = $this->lock($delivery);
                $this->assertStatus($locked, [
                    Delivery::STATUS_PICKED_UP,
                    Delivery::STATUS_IN_TRANSIT,
                    Delivery::STATUS_OUT_FOR_DELIVERY,
                ]);
                $locked->load('stops');

                if ($locked->hasPendingStops()) {
                    abort(422, 'Complete every stop on the route before marking the parcel delivered.');
                }

                $incoming = array_values($photos);

                if ($signature !== null) {
                    $incoming[] = $signature;
                }

                $existing = $locked->proofs()->count();

                if ($existing + count($incoming) > $maxPhotos) {
                    abort(422, 'A delivery can keep at most '.$maxPhotos.' proof photos.');
                }

                foreach ($photos as $photo) {
                    $attributes = $this->proofs->store($photo, $locked, 'photo');
                    $stored[] = $attributes['path'];

                    $locked->proofs()->create($attributes);
                }

                if ($signature !== null) {
                    $attributes = $this->proofs->store($signature, $locked, 'signature');
                    $stored[] = $attributes['path'];

                    $locked->proofs()->create($attributes);
                }

                $codCollected = $locked->payment_method === 'cod';

                $locked->forceFill([
                    'status' => Delivery::STATUS_DELIVERED,
                    'delivered_at' => now(),
                    'arrived_at' => $locked->arrived_at ?? now(),
                    'recipient_name' => $input['recipient_name'],
                    'pod_notes' => $input['notes'] ?? null,
                    'pod_lat' => $input['latitude'] ?? $locked->current_lat ?? $locked->dropoff_lat,
                    'pod_lng' => $input['longitude'] ?? $locked->current_lng ?? $locked->dropoff_lng,
                    'receipt_status' => Delivery::RECEIPT_PENDING,
                    'cod_amount' => $codCollected ? (int) $locked->fee : $locked->cod_amount,
                    'cod_collected_at' => $codCollected ? now() : $locked->cod_collected_at,
                ])->save();

                $this->recordEvent($locked, Delivery::STATUS_DELIVERED, 'Delivered', sprintf(
                    'Handed to %s.%s%s',
                    $locked->recipient_name,
                    ($input['notes'] ?? null) ? ' '.$input['notes'] : '',
                    $codCollected ? ' COD '.$locked->fee.' '.$locked->currency.' collected.' : '',
                ), $actor, $input['latitude'] ?? null, $input['longitude'] ?? null);

                if ($locked->user !== null) {
                    $this->loyalty->awardSpend(
                        $locked->user,
                        (int) $locked->fee,
                        LoyaltyTransaction::SOURCE_DELIVERY,
                        (int) $locked->id,
                        'Delivery '.$locked->code,
                    );
                }

                return $locked;
            });
        } catch (Throwable $exception) {
            foreach ($stored as $path) {
                $this->proofs->delete($path);
            }

            throw $exception;
        }

        $this->notifyShipper($delivery, 'delivery.delivered', 'Parcel delivered', sprintf(
            'Delivery %s was delivered to %s.',
            $delivery->code,
            $delivery->recipient_name ?: $delivery->dropoff_name,
        ));

        $this->broadcastDelivery($delivery->fresh(['events', 'driver', 'courierPartner', 'proofs']));

        $this->tripAlerts->arriveSource(TripAlert::SOURCE_DELIVERY, (int) $delivery->id);

        return $delivery->fresh(['events', 'driver', 'courierPartner', 'proofs']);
    }

    public function fail(Delivery $delivery, User $actor, string $reason, ?float $latitude = null, ?float $longitude = null, ?string $clientId = null): Delivery
    {
        $delivery = DB::transaction(function () use ($delivery, $actor, $reason, $latitude, $longitude, $clientId) {
            $locked = $this->lock($delivery);
            $this->assertStatus($locked, Delivery::TRACKABLE_STATUSES);

            $locked->forceFill([
                'status' => Delivery::STATUS_FAILED,
                'failed_at' => now(),
                'failure_reason' => $reason,
            ])->save();

            $this->recordEvent($locked, Delivery::STATUS_FAILED, 'Delivery failed', $reason, $actor, $latitude, $longitude, $clientId);

            return $locked;
        });

        $this->notifyShipper($delivery, 'delivery.failed', 'Delivery could not be completed', sprintf(
            'Delivery %s failed: %s. Contact the courier to arrange another attempt.',
            $delivery->code,
            $reason,
        ));

        $this->broadcastDelivery($delivery->fresh(['events', 'driver', 'courierPartner', 'proofs']));

        $this->tripAlerts->cancelForSource(TripAlert::SOURCE_DELIVERY, (int) $delivery->id);

        return $delivery->fresh(['events', 'driver', 'courierPartner', 'proofs']);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function updateStop(
        Delivery $delivery,
        DeliveryStop $stop,
        User $actor,
        string $action,
        array $input = [],
        ?string $clientId = null,
    ): Delivery {
        $delivery = DB::transaction(function () use ($delivery, $stop, $actor, $action, $input, $clientId) {
            $locked = $this->lock($delivery);
            $this->assertStatus($locked, Delivery::TRACKABLE_STATUSES);

            $current = $locked->stops()
                ->where('status', '!=', DeliveryStop::STATUS_DEPARTED)
                ->orderBy('position')
                ->lockForUpdate()
                ->first();

            if ($current === null) {
                abort(422, 'Every stop on this route is already complete.');
            }

            if ((int) $current->id !== (int) $stop->id) {
                abort(422, 'Complete the stops in route order.');
            }

            if ($action === 'arrive') {
                if ($current->status === DeliveryStop::STATUS_ARRIVED) {
                    abort(422, 'This stop is already marked as reached.');
                }

                $current->forceFill([
                    'status' => DeliveryStop::STATUS_ARRIVED,
                    'arrived_at' => now(),
                ])->save();

                $this->recordEvent(
                    $locked,
                    Delivery::EVENT_STOP_ARRIVED,
                    'Stop '.$current->position.' reached',
                    $input['note'] ?? 'Arrived at '.$current->address.'.',
                    $actor,
                    $input['latitude'] ?? $current->lat,
                    $input['longitude'] ?? $current->lng,
                    $clientId,
                );
            } elseif ($action === 'depart') {
                if ($current->status !== DeliveryStop::STATUS_ARRIVED) {
                    abort(422, 'Mark the stop as reached before leaving it.');
                }

                $current->forceFill([
                    'status' => DeliveryStop::STATUS_DEPARTED,
                    'departed_at' => now(),
                ])->save();

                $this->recordEvent(
                    $locked,
                    Delivery::EVENT_STOP_DEPARTED,
                    'Left stop '.$current->position,
                    $input['note'] ?? 'Departed '.$current->address.'.',
                    $actor,
                    $input['latitude'] ?? $current->lat,
                    $input['longitude'] ?? $current->lng,
                    $clientId,
                );
            } else {
                abort(422, 'Choose arrive or depart for a stop.');
            }

            return $locked;
        });

        $this->notifyShipper($delivery, 'delivery.stop_'.$action, 'Route stop updated', sprintf(
            'Delivery %s: stop %d %s.',
            $delivery->code,
            $stop->position,
            $action === 'arrive' ? 'reached' : 'complete',
        ));

        $this->broadcastDelivery($delivery->fresh(['events', 'driver', 'courierPartner', 'proofs', 'stops', 'warehouseSlot']));

        return $delivery->fresh(['events', 'driver', 'courierPartner', 'proofs', 'stops', 'warehouseSlot']);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function receipt(Delivery $delivery, User $actor, array $input): Delivery
    {
        $delivery = DB::transaction(function () use ($delivery, $actor, $input) {
            $locked = $this->lock($delivery);

            if ($locked->status !== Delivery::STATUS_DELIVERED) {
                abort(422, 'Goods can only be received after the parcel is delivered.');
            }

            if (! $locked->canConfirmReceipt()) {
                abort(422, 'A receipt has already been recorded for this delivery.');
            }

            $condition = (string) ($input['condition'] ?? Delivery::CONDITION_GOOD);

            if (! array_key_exists($condition, Delivery::RECEIPT_CONDITIONS)) {
                abort(422, 'Choose a valid receipt condition.');
            }

            $note = trim((string) ($input['note'] ?? ''));

            if ($condition !== Delivery::CONDITION_GOOD && $note === '') {
                abort(422, 'Describe the damage or missing goods.');
            }

            $status = $condition === Delivery::CONDITION_GOOD
                ? Delivery::RECEIPT_CONFIRMED
                : Delivery::RECEIPT_DISPUTED;

            $locked->forceFill([
                'receipt_status' => $status,
                'receipt_condition' => $condition,
                'received_by' => $input['received_by'] ?? $locked->recipient_name,
                'receipt_note' => $note !== '' ? $note : null,
                'received_at' => now(),
            ])->save();

            $this->recordEvent(
                $locked,
                $status,
                $status === Delivery::RECEIPT_CONFIRMED ? 'Goods received' : 'Receipt disputed',
                $note !== '' ? $note : Delivery::RECEIPT_CONDITIONS[$condition],
                $actor,
            );

            return $locked;
        });

        $this->notifyPartner(
            $delivery,
            $delivery->receipt_status === Delivery::RECEIPT_DISPUTED ? 'delivery.receipt_disputed' : 'delivery.receipt_confirmed',
            $delivery->receipt_status === Delivery::RECEIPT_DISPUTED ? 'Receipt disputed' : 'Goods received',
            sprintf(
                'Delivery %s: %s%s',
                $delivery->code,
                Delivery::RECEIPT_CONDITIONS[$delivery->receipt_condition] ?? 'Receipt recorded',
                $delivery->receipt_note ? ' · '.$delivery->receipt_note : '',
            ),
        );

        $this->broadcastDelivery($delivery->fresh(['events', 'driver', 'courierPartner', 'proofs', 'stops', 'warehouseSlot']));

        return $delivery->fresh(['events', 'driver', 'courierPartner', 'proofs', 'stops', 'warehouseSlot']);
    }

    /**
     * Apply a queued driver-app action. The client id is the idempotency key;
     * replaying the same batch never duplicates events.
     *
     * @param  array<string, mixed>  $payload
     */
    public function syncAction(Delivery $delivery, User $actor, string $action, array $payload, string $clientId): Delivery
    {
        $alreadyApplied = DeliveryEvent::query()
            ->where('delivery_id', $delivery->id)
            ->where('client_id', $clientId)
            ->exists();

        if ($alreadyApplied) {
            return $delivery->fresh(['events', 'driver', 'courierPartner', 'proofs', 'stops', 'warehouseSlot']);
        }

        match ($action) {
            'accept' => $this->accept($delivery, $actor, $payload, $clientId),
            'reject' => $this->reject($delivery, $actor, (string) ($payload['reason'] ?? 'Declined by the driver.'), $clientId),
            'pickup' => $this->pickup($delivery, $actor, $payload, $clientId),
            'transit' => $this->transit($delivery, $actor, $payload['note'] ?? null, $clientId),
            'arrive' => $this->arrive($delivery, $actor, $payload['note'] ?? null, $clientId),
            'delay' => $this->delay(
                $delivery,
                $actor,
                (int) ($payload['minutes'] ?? 30),
                $payload['note'] ?? null,
                $clientId,
            ),
            'fail' => $this->fail(
                $delivery,
                $actor,
                (string) ($payload['reason'] ?? 'Delivery failed.'),
                isset($payload['latitude']) ? (float) $payload['latitude'] : null,
                isset($payload['longitude']) ? (float) $payload['longitude'] : null,
                $clientId,
            ),
            'stop_arrive', 'stop_depart' => $this->syncStop(
                $delivery,
                $actor,
                $action === 'stop_arrive' ? 'arrive' : 'depart',
                $payload,
                $clientId,
            ),
            default => abort(422, 'This action cannot be synced from the driver app.'),
        };

        return $delivery->fresh(['events', 'driver', 'courierPartner', 'proofs', 'stops', 'warehouseSlot']);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function syncStop(Delivery $delivery, User $actor, string $action, array $payload, string $clientId): Delivery
    {
        $stop = $delivery->stops()->find((int) ($payload['stop_id'] ?? 0));

        if ($stop === null) {
            abort(422, 'Choose a stop on this delivery.');
        }

        return $this->updateStop($delivery, $stop, $actor, $action, $payload, $clientId);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function reschedule(Delivery $delivery, User $actor, array $input): Delivery
    {
        $delivery = DB::transaction(function () use ($delivery, $actor, $input) {
            $locked = $this->lock($delivery);

            if (! $locked->canReschedule()) {
                abort(422, 'This delivery can no longer be rescheduled.');
            }

            $when = Carbon::parse($input['estimated_delivery_at']);

            if ($when->isPast()) {
                abort(422, 'Choose a pickup time in the future.');
            }

            $maxDays = max(1, (int) config('delivery.policy.reschedule_max_days', 30));

            if ($when->gt(now()->addDays($maxDays))) {
                abort(422, 'A delivery can only be rescheduled within '.$maxDays.' days.');
            }

            $currentSlot = $locked->warehouseSlot;
            $slot = $currentSlot;
            $requestedSlot = $input['warehouse_slot_id'] ?? null;

            if ($requestedSlot !== null && (int) $requestedSlot !== (int) ($currentSlot?->id)) {
                $slot = $this->slots->book((int) $requestedSlot, $this->partner($locked->courier_partner_id));
            }

            $locked->forceFill([
                'estimated_delivery_at' => $when,
                'warehouse_slot_id' => $slot?->id,
            ])->save();

            if ($currentSlot !== null && (int) $currentSlot->id !== (int) $slot?->id) {
                $this->slots->release($currentSlot);
            }

            $this->recordEvent($locked, $locked->status, 'Delivery rescheduled', sprintf(
                'New ETA %s%s',
                $when->format('M j, H:i'),
                $input['note'] ?? '',
            ), $actor);

            return $locked;
        });

        $this->notifyPartner($delivery, 'delivery.rescheduled', 'Delivery rescheduled', sprintf(
            'Delivery %s now expects pickup by %s.',
            $delivery->code,
            $delivery->estimated_delivery_at?->format('M j, H:i') ?? '—',
        ));

        $this->broadcastDelivery($delivery->fresh(['events', 'driver', 'courierPartner', 'proofs']));

        return $delivery->fresh(['events', 'driver', 'courierPartner', 'proofs']);
    }

    public function rate(Delivery $delivery, User $actor, int $rating, ?string $note = null): Delivery
    {
        $min = max(1, (int) config('delivery.policy.rating_min', 1));
        $max = max($min, (int) config('delivery.policy.rating_max', 5));

        if ($rating < $min || $rating > $max) {
            abort(422, 'Rate the delivery between '.$min.' and '.$max.' stars.');
        }

        $delivery = DB::transaction(function () use ($delivery, $rating, $note) {
            $locked = $this->lock($delivery);

            if ($locked->status !== Delivery::STATUS_DELIVERED) {
                abort(422, 'Only a delivered parcel can be rated.');
            }

            if ($locked->rated_at !== null) {
                abort(422, 'This delivery has already been rated.');
            }

            $locked->forceFill([
                'rating' => $rating,
                'rating_note' => $note,
                'rated_at' => now(),
            ])->save();

            return $locked;
        });

        $this->notifyPartner($delivery, 'delivery.rated', 'New delivery rating', sprintf(
            'Delivery %s was rated %d/%d%s',
            $delivery->code,
            $rating,
            $max,
            $note ? ' · '.$note : '',
        ));

        $this->broadcastDelivery($delivery->fresh(['events', 'driver', 'courierPartner', 'proofs']));

        return $delivery->fresh(['events', 'driver', 'courierPartner', 'proofs']);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function ping(Delivery $delivery, User $actor, array $input): DeliveryTrackPoint
    {
        $alerts = [];
        $duplicate = false;

        $point = DB::transaction(function () use ($delivery, $actor, $input, &$alerts, &$duplicate) {
            $locked = $this->lock($delivery);

            if (! in_array($locked->status, Delivery::TRACKABLE_STATUSES, true)) {
                abort(422, 'Location pings are only accepted while the parcel is moving.');
            }

            $clientId = $input['client_id'] ?? null;

            if ($clientId !== null) {
                $existing = $locked->trackPoints()->where('client_id', $clientId)->first();

                if ($existing !== null) {
                    $duplicate = true;

                    return $existing;
                }
            }

            $point = $locked->trackPoints()->create([
                'user_id' => $actor->id,
                'latitude' => $input['latitude'],
                'longitude' => $input['longitude'],
                'accuracy' => $input['accuracy'] ?? null,
                'heading' => $input['heading'] ?? null,
                'speed_kph' => $input['speed_kph'] ?? null,
                'client_id' => $clientId,
                'recorded_at' => isset($input['recorded_at']) ? Carbon::parse($input['recorded_at']) : now(),
            ]);

            $locked->forceFill([
                'current_lat' => $input['latitude'],
                'current_lng' => $input['longitude'],
                'location_updated_at' => now(),
            ])->save();

            $alerts = $this->detectGeofence($locked, (float) $input['latitude'], (float) $input['longitude'], $actor);

            $keep = max(10, (int) config('delivery.tracking.points_limit', 200));
            $cutoffId = $locked->trackPoints()
                ->orderByDesc('recorded_at')
                ->orderByDesc('id')
                ->skip($keep)
                ->value('id');

            if ($cutoffId !== null) {
                $locked->trackPoints()->where('id', '<=', $cutoffId)->delete();
            }

            return $point;
        });

        if (! $duplicate) {
            $this->broadcastSafely(new DeliveryLocationUpdated($delivery->fresh(), $point));

            $this->tripAlerts->observeSource(
                TripAlert::SOURCE_DELIVERY,
                (int) $delivery->id,
                (float) $input['latitude'],
                (float) $input['longitude'],
            );
        }

        foreach ($alerts as $alert) {
            $this->notifyShipper($delivery, 'delivery.geofence', $alert['title'], $alert['body']);
        }

        if ($alerts !== []) {
            $this->broadcastDelivery($delivery->fresh(['events', 'driver', 'courierPartner', 'proofs', 'stops', 'warehouseSlot']));
        }

        return $point;
    }

    /**
     * One-off arrival alerts when a driver ping enters the pickup, stop or
     * dropoff radius. Each target alerts at most once per delivery.
     *
     * @return list<array{title: string, body: string}>
     */
    private function detectGeofence(Delivery $delivery, float $latitude, float $longitude, ?User $actor): array
    {
        $radiusKm = max(50, (int) config('delivery.geofence.radius_m', 300)) / 1000;
        $delivery->loadMissing('stops');
        $targets = [];

        if ($delivery->picked_up_at === null && $delivery->pickup_lat !== null && $delivery->pickup_lng !== null) {
            $targets[] = [
                'label' => 'Near pickup',
                'place' => 'the pickup point',
                'latitude' => (float) $delivery->pickup_lat,
                'longitude' => (float) $delivery->pickup_lng,
                'title' => 'Courier is near the pickup',
            ];
        }

        foreach ($delivery->stops as $stop) {
            if ($stop->isDeparted() || $stop->lat === null || $stop->lng === null) {
                continue;
            }

            $targets[] = [
                'label' => 'Near stop '.$stop->position,
                'place' => 'stop '.$stop->position,
                'latitude' => (float) $stop->lat,
                'longitude' => (float) $stop->lng,
                'title' => 'Courier is near stop '.$stop->position,
            ];
        }

        if ($delivery->delivered_at === null && $delivery->dropoff_lat !== null && $delivery->dropoff_lng !== null) {
            $targets[] = [
                'label' => 'Near dropoff',
                'place' => 'the dropoff',
                'latitude' => (float) $delivery->dropoff_lat,
                'longitude' => (float) $delivery->dropoff_lng,
                'title' => 'Courier is near the dropoff',
            ];
        }

        $alerts = [];

        foreach ($targets as $target) {
            $distance = $this->geo->distanceKm($latitude, $longitude, $target['latitude'], $target['longitude']);

            if ($distance > $radiusKm) {
                continue;
            }

            $exists = $delivery->events()
                ->where('status', Delivery::EVENT_GEOFENCE)
                ->where('label', $target['label'])
                ->exists();

            if ($exists) {
                continue;
            }

            $this->recordEvent(
                $delivery,
                Delivery::EVENT_GEOFENCE,
                $target['label'],
                sprintf('Driver is %d m from %s.', (int) round($distance * 1000), $target['place']),
                $actor,
                $latitude,
                $longitude,
            );

            $alerts[] = [
                'title' => $target['title'],
                'body' => sprintf('Delivery %s is within %d m of %s.', $delivery->code, (int) round($radiusKm * 1000), $target['place']),
            ];
        }

        return $alerts;
    }

    private function lock(Delivery $delivery): Delivery
    {
        return Delivery::query()->whereKey($delivery->getKey())->lockForUpdate()->firstOrFail();
    }

    /**
     * @param  list<string>  $allowed
     */
    private function assertStatus(Delivery $delivery, array $allowed): void
    {
        if (! in_array($delivery->status, $allowed, true)) {
            abort(422, 'This action is not available at the current delivery stage.');
        }
    }

    private function recordEvent(
        Delivery $delivery,
        string $status,
        string $label,
        ?string $note,
        ?User $actor = null,
        float|int|string|null $latitude = null,
        float|int|string|null $longitude = null,
        ?string $clientId = null,
    ): void {
        $attributes = [
            'user_id' => $actor?->id,
            'status' => $status,
            'label' => $label,
            'note' => $note,
            'latitude' => $latitude,
            'longitude' => $longitude,
            'occurred_at' => now(),
        ];

        if ($clientId !== null) {
            $delivery->events()->firstOrCreate(
                ['client_id' => $clientId],
                $attributes,
            );

            return;
        }

        $delivery->events()->create($attributes);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function notifyShipper(Delivery $delivery, string $type, string $title, ?string $body, array $extra = []): void
    {
        $delivery->loadMissing('user');

        if ($delivery->user === null) {
            return;
        }

        $this->notifications->notify($delivery->user, $type, $title, $body, [
            'delivery_id' => $delivery->id,
            'code' => $delivery->code,
            'status' => $delivery->status,
            'courier_partner_id' => $delivery->courier_partner_id,
            ...$extra,
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function notifyPartner(Delivery $delivery, string $type, string $title, ?string $body, ?int $exceptUserId = null, array $extra = []): void
    {
        $delivery->loadMissing('courierPartner');

        $userId = $delivery->courierPartner?->user_id;

        if ($userId === null || ($exceptUserId !== null && (int) $userId === $exceptUserId)) {
            return;
        }

        $this->notifications->notify($userId, $type, $title, $body, [
            'delivery_id' => $delivery->id,
            'code' => $delivery->code,
            'status' => $delivery->status,
            'courier_partner_id' => $delivery->courier_partner_id,
            ...$extra,
        ]);
    }

    private function broadcastDelivery(Delivery $delivery): void
    {
        $this->broadcastSafely(new DeliveryUpdated($delivery->loadMissing('stops')));
    }

    private function partner(mixed $id): CourierPartner
    {
        $partner = CourierPartner::query()
            ->active()
            ->find((int) $id);

        if ($partner === null) {
            abort(422, 'Choose an active courier partner.');
        }

        return $partner;
    }

    /**
     * @return array<string, mixed>
     */
    private function service(string $key): array
    {
        $service = config('delivery.services.'.$key);

        if (! is_array($service)) {
            abort(422, 'Choose a supported service.');
        }

        return $service;
    }

    /**
     * @return array<string, mixed>
     */
    private function size(string $key): array
    {
        $size = config('delivery.sizes.'.$key);

        if (! is_array($size)) {
            abort(422, 'Choose a supported parcel size.');
        }

        return $size;
    }

    /**
     * @param  array<string, mixed>  $service
     */
    private function boundedFee(int $fee, array $service): int
    {
        $min = max(0, (int) ($service['min_fee'] ?? 0));
        $max = max(0, (int) ($service['max_fee'] ?? 0));

        if ($min > 0) {
            $fee = max($fee, $min);
        }

        if ($max > 0) {
            $fee = min($fee, $max);
        }

        return max(0, $fee);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function distance(array $input): float
    {
        $points = [];

        if (isset($input['pickup_lat'], $input['pickup_lng'])) {
            $points[] = [(float) $input['pickup_lat'], (float) $input['pickup_lng']];
        }

        foreach ((array) ($input['stops'] ?? []) as $stop) {
            if (isset($stop['latitude'], $stop['longitude'])) {
                $points[] = [(float) $stop['latitude'], (float) $stop['longitude']];
            }
        }

        if (isset($input['dropoff_lat'], $input['dropoff_lng'])) {
            $points[] = [(float) $input['dropoff_lat'], (float) $input['dropoff_lng']];
        }

        if (count($points) < 2) {
            return (float) config('delivery.default_distance_km', 8);
        }

        $straight = 0.0;

        for ($index = 1; $index < count($points); $index++) {
            $straight += $this->geo->distanceKm(
                $points[$index - 1][0],
                $points[$index - 1][1],
                $points[$index][0],
                $points[$index][1],
            );
        }

        return max(1.0, round($straight * 1.3, 1));
    }

    private function uniqueCode(): string
    {
        $prefix = (string) config('delivery.tracking_prefix', 'ATD');

        do {
            $code = strtoupper($prefix.'-'.Str::random(8));
        } while (Delivery::query()->where('code', $code)->exists());

        return $code;
    }
}
