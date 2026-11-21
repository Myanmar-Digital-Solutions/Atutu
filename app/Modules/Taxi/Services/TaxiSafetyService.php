<?php

namespace App\Modules\Taxi\Services;

use App\Modules\Integrations\Services\IntegrationEventBridge;
use App\Modules\Integrations\Sms\Contracts\SmsSender;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Taxi\Models\TaxiRide;
use App\Modules\Taxi\Models\TaxiSafetyContact;
use App\Modules\Taxi\Models\TaxiSafetyEvent;
use App\Modules\Users\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class TaxiSafetyService
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly IntegrationEventBridge $integrations,
        private readonly SmsSender $sms,
    ) {}

    /**
     * @return Collection<int, TaxiSafetyContact>
     */
    public function contacts(User $user): Collection
    {
        return TaxiSafetyContact::query()
            ->where('user_id', $user->id)
            ->orderByDesc('is_primary')
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function saveContact(User $user, array $data, ?TaxiSafetyContact $contact = null): TaxiSafetyContact
    {
        $max = max(1, (int) config('atutu.taxi.safety.max_contacts', 5));

        if ($contact === null) {
            $count = TaxiSafetyContact::query()->where('user_id', $user->id)->count();

            if ($count >= $max) {
                throw ValidationException::withMessages([
                    'contact' => ["You can save up to {$max} emergency contacts."],
                ]);
            }

            $contact = new TaxiSafetyContact(['user_id' => $user->id]);
        }

        if ((int) $contact->user_id !== (int) $user->id) {
            throw ValidationException::withMessages([
                'contact' => ['This contact belongs to another account.'],
            ]);
        }

        $isPrimary = array_key_exists('is_primary', $data)
            ? (bool) $data['is_primary']
            : (bool) $contact->is_primary;

        if ($isPrimary) {
            TaxiSafetyContact::query()
                ->where('user_id', $user->id)
                ->whereKeyNot($contact->id ?? 0)
                ->update(['is_primary' => false]);
        }

        $contact->forceFill([
            'user_id' => $user->id,
            'name' => array_key_exists('name', $data)
                ? trim((string) $data['name'])
                : $contact->name,
            'phone' => array_key_exists('phone', $data)
                ? trim((string) $data['phone'])
                : $contact->phone,
            'relationship' => array_key_exists('relationship', $data)
                ? (trim((string) $data['relationship']) !== '' ? trim((string) $data['relationship']) : null)
                : $contact->relationship,
            'is_primary' => $isPrimary,
            'notify_on_ride' => array_key_exists('notify_on_ride', $data)
                ? (bool) $data['notify_on_ride']
                : ($contact->exists ? (bool) $contact->notify_on_ride : true),
        ])->save();

        return $contact->fresh();
    }

    public function deleteContact(User $user, TaxiSafetyContact $contact): void
    {
        if ((int) $contact->user_id !== (int) $user->id) {
            throw ValidationException::withMessages([
                'contact' => ['This contact belongs to another account.'],
            ]);
        }

        $contact->delete();
    }

    /**
     * @return array<string, mixed>
     */
    public function startShare(User $rider, TaxiRide $ride, ?int $minutes = null): array
    {
        if ((int) $ride->rider_id !== (int) $rider->id) {
            throw ValidationException::withMessages([
                'ride' => ['You can only share your own rides.'],
            ]);
        }

        if (! $ride->isActive()) {
            throw ValidationException::withMessages([
                'ride' => ['Only an active ride can be shared live.'],
            ]);
        }

        $maxHours = max(1, (int) config('atutu.taxi.safety.share_max_hours', 24));
        $default = max(5, (int) config('atutu.taxi.safety.share_ttl_minutes', 120));
        $minutes = $minutes === null ? $default : max(5, min($maxHours * 60, $minutes));

        if (! $ride->isShareActive()) {
            $ride->share_token = $this->shareToken();
        }

        $ride->forceFill([
            'share_token' => $ride->share_token,
            'share_expires_at' => now()->addMinutes($minutes),
        ])->save();

        $ride->safetyEvents()->create([
            'user_id' => $rider->id,
            'type' => TaxiSafetyEvent::TYPE_SHARE,
            'status' => TaxiSafetyEvent::STATUS_OPEN,
            'latitude' => $ride->pickup_lat,
            'longitude' => $ride->pickup_lng,
            'message' => 'Live trip link created.',
            'metadata' => ['minutes' => $minutes],
        ]);

        return $this->sharePayload($ride);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function revokeShare(User $rider, TaxiRide $ride): ?array
    {
        if ((int) $ride->rider_id !== (int) $rider->id) {
            throw ValidationException::withMessages([
                'ride' => ['You can only stop sharing your own rides.'],
            ]);
        }

        $previous = $this->sharePayload($ride);

        $ride->forceFill([
            'share_token' => null,
            'share_expires_at' => null,
        ])->save();

        $ride->safetyEvents()
            ->where('type', TaxiSafetyEvent::TYPE_SHARE)
            ->where('status', TaxiSafetyEvent::STATUS_OPEN)
            ->update(['status' => TaxiSafetyEvent::STATUS_RESOLVED, 'resolved_at' => now()]);

        return $previous;
    }

    /**
     * Public, unauthenticated view of a shared ride. It never exposes fare,
     * rider identity, a pickup PIN or rider notes.
     *
     * @return array<string, mixed>
     */
    public function publicShare(string $token): array
    {
        $ride = TaxiRide::query()
            ->with(['driver.user', 'driver.vehicleType', 'vehicleType'])
            ->where('share_token', $token)
            ->first();

        if ($ride === null || ! $ride->isShareActive()) {
            abort(404, 'This trip link is no longer active.');
        }

        $driver = $ride->driver;
        $eta = null;

        if ($driver !== null && $driver->hasLocation() && in_array($ride->status, [
            TaxiRide::STATUS_ASSIGNED,
            TaxiRide::STATUS_ARRIVED,
            TaxiRide::STATUS_IN_PROGRESS,
        ], true)) {
            $eta = [
                'phase' => $ride->status === TaxiRide::STATUS_IN_PROGRESS ? 'to_dropoff' : 'to_pickup',
            ];
        }

        return [
            'code' => $ride->code,
            'status' => $ride->status,
            'is_active' => $ride->isActive(),
            'pickup' => [
                'address' => $ride->pickup_address,
                'latitude' => (float) $ride->pickup_lat,
                'longitude' => (float) $ride->pickup_lng,
            ],
            'dropoff' => [
                'address' => $ride->dropoff_address,
                'latitude' => (float) $ride->dropoff_lat,
                'longitude' => (float) $ride->dropoff_lng,
            ],
            'ride_type' => $ride->vehicleType === null ? null : [
                'id' => $ride->vehicleType->id,
                'name' => $ride->vehicleType->name,
                'code' => $ride->vehicleType->code,
            ],
            'driver' => $driver === null ? null : [
                'name' => $driver->user?->name,
                'rating' => (float) $driver->rating_avg,
                'vehicle' => [
                    'make' => $driver->vehicle_make,
                    'model' => $driver->vehicle_model,
                    'color' => $driver->vehicle_color,
                    'plate_number' => $driver->plate_number,
                ],
                'location' => $driver->coordinates() === null ? null : [
                    ...$driver->coordinates(),
                    'heading' => $driver->heading,
                    'updated_at' => optional($driver->location_updated_at)->toIso8601String(),
                ],
            ],
            'eta' => $eta,
            'started_at' => optional($ride->started_at)->toIso8601String(),
            'share_expires_at' => optional($ride->share_expires_at)->toIso8601String(),
        ];
    }

    /**
     * Raise an SOS, alert the saved emergency contacts by SMS and notify the
     * operations team and the other ride participant.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function triggerSos(User $user, ?TaxiRide $ride, array $data): array
    {
        if ($ride !== null) {
            $isRider = (int) $ride->rider_id === (int) $user->id;
            $isDriver = $ride->driver !== null && (int) $ride->driver->user_id === (int) $user->id;

            if (! $isRider && ! $isDriver) {
                throw ValidationException::withMessages([
                    'ride' => ['You did not take part in this ride.'],
                ]);
            }
        }

        $latitude = isset($data['latitude']) ? (float) $data['latitude'] : null;
        $longitude = isset($data['longitude']) ? (float) $data['longitude'] : null;

        $event = TaxiSafetyEvent::query()->create([
            'user_id' => $user->id,
            'ride_id' => $ride?->id,
            'type' => TaxiSafetyEvent::TYPE_SOS,
            'status' => TaxiSafetyEvent::STATUS_OPEN,
            'latitude' => $latitude,
            'longitude' => $longitude,
            'message' => isset($data['message']) && trim((string) $data['message']) !== ''
                ? trim((string) $data['message'])
                : 'Emergency assistance requested.',
            'metadata' => ['source' => $data['source'] ?? 'app'],
        ]);

        $share = null;

        if ($ride !== null && $ride->isActive()) {
            $share = $ride->isShareActive()
                ? $this->sharePayload($ride)
                : $this->startShare($ride->rider()->first() ?? $user, $ride);
        }

        $notified = $this->alertContacts($user, $event, $ride, $share);

        $event->forceFill([
            'metadata' => [
                ...($event->metadata ?? []),
                'contacts_notified' => $notified,
                'share_token' => $share['token'] ?? null,
            ],
        ])->save();

        if ((bool) config('atutu.taxi.safety.sos_notify_admins', true)) {
            $this->notifications->notifyAdmins(
                'taxi.sos',
                'Taxi SOS raised',
                ($user->name ?? 'A rider').' raised an emergency'
                    .($ride !== null ? ' on ride '.$ride->code : '').'.',
                [
                    'safety_event_id' => $event->id,
                    'ride_id' => $ride?->id,
                    'ride_code' => $ride?->code,
                    'user_id' => $user->id,
                    'latitude' => $latitude,
                    'longitude' => $longitude,
                ],
            );
        }

        if ($ride !== null) {
            $otherUserId = (int) $ride->rider_id === (int) $user->id
                ? $ride->driver?->user_id
                : $ride->rider_id;

            if ($otherUserId !== null && (int) $otherUserId !== (int) $user->id) {
                $this->notifications->notify(
                    (int) $otherUserId,
                    'taxi.safety_alert',
                    'Safety alert on your ride',
                    'An emergency alert was raised on ride '.$ride->code.'. Stay safe and contact support if needed.',
                    ['ride_id' => $ride->id, 'ride_code' => $ride->code, 'safety_event_id' => $event->id],
                );
            }
        }

        $this->integrations->event('taxi.sos_triggered', [
            'safety_event_id' => $event->id,
            'user_id' => $user->id,
            'ride_id' => $ride?->id,
            'ride_code' => $ride?->code,
            'latitude' => $latitude,
            'longitude' => $longitude,
            'contacts_notified' => $notified,
            'share_token' => $share['token'] ?? null,
        ]);

        return [
            'event' => $this->eventPayload($event->fresh()),
            'contacts_notified' => $notified,
            'share' => $share,
        ];
    }

    public function resolve(User $admin, TaxiSafetyEvent $event, ?string $resolution = null): TaxiSafetyEvent
    {
        $event->forceFill([
            'status' => TaxiSafetyEvent::STATUS_RESOLVED,
            'resolved_by' => $admin->id,
            'resolved_at' => now(),
            'metadata' => [
                ...($event->metadata ?? []),
                'resolution' => $resolution,
            ],
        ])->save();

        $this->notifications->notify(
            (int) $event->user_id,
            'taxi.safety_resolved',
            'Safety alert closed',
            'Our safety team has closed the alert you raised.',
            ['safety_event_id' => $event->id],
        );

        return $event->fresh();
    }

    /**
     * @return Collection<int, TaxiSafetyEvent>
     */
    public function events(User $user, int $limit = 20): Collection
    {
        return TaxiSafetyEvent::query()
            ->with(['ride'])
            ->where('user_id', $user->id)
            ->latest('id')
            ->limit(max(1, min(100, $limit)))
            ->get();
    }

    /**
     * @return Collection<int, TaxiSafetyEvent>
     */
    public function openEvents(int $limit = 50): Collection
    {
        return TaxiSafetyEvent::query()
            ->with(['user', 'ride'])
            ->where('status', TaxiSafetyEvent::STATUS_OPEN)
            ->where('type', TaxiSafetyEvent::TYPE_SOS)
            ->latest('id')
            ->limit(max(1, min(200, $limit)))
            ->get();
    }

    /**
     * @return array<string, mixed>
     */
    public function eventPayload(TaxiSafetyEvent $event): array
    {
        return [
            'id' => $event->id,
            'type' => $event->type,
            'status' => $event->status,
            'ride_id' => $event->ride_id,
            'ride_code' => $event->ride?->code,
            'latitude' => $event->latitude,
            'longitude' => $event->longitude,
            'message' => $event->message,
            'metadata' => $event->metadata,
            'resolved_at' => optional($event->resolved_at)->toIso8601String(),
            'created_at' => optional($event->created_at)->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function sharePayload(TaxiRide $ride): array
    {
        return [
            'token' => $ride->share_token,
            'url' => $ride->share_token === null
                ? null
                : rtrim((string) config('app.url'), '/').'/api/taxi/share/'.$ride->share_token,
            'path' => $ride->share_token === null ? null : '/api/taxi/share/'.$ride->share_token,
            'active' => $ride->isShareActive(),
            'expires_at' => optional($ride->share_expires_at)->toIso8601String(),
        ];
    }

    private function shareToken(): string
    {
        do {
            $token = Str::random(40);
        } while (TaxiRide::query()->where('share_token', $token)->exists());

        return $token;
    }

    /**
     * @param  array<string, mixed>|null  $share
     */
    private function alertContacts(User $user, TaxiSafetyEvent $event, ?TaxiRide $ride, ?array $share): int
    {
        $contacts = $this->contacts($user)->where('notify_on_ride', true);

        if ($contacts->isEmpty()) {
            return 0;
        }

        $mapLink = $event->latitude !== null && $event->longitude !== null
            ? 'https://maps.openstreetmap.org/?mlat='.$event->latitude.'&mlon='.$event->longitude.'#map=16/'
                .$event->latitude.'/'.$event->longitude
            : null;

        $message = 'Atutu Safety Alert: '.($user->name ?? 'Your contact')
            .' requested emergency help'
            .($ride !== null ? ' during taxi ride '.$ride->code : '')
            .'.'
            .($share['url'] ?? null ? ' Live trip: '.$share['url'].'.' : '')
            .($mapLink !== null ? ' Location: '.$mapLink.'.' : '');

        $sent = 0;

        foreach ($contacts as $contact) {
            try {
                $this->sms->send((string) $contact->phone, $message);
                $sent++;
            } catch (Throwable) {
                // A failed SMS must not hide the SOS from the operations team.
            }
        }

        return $sent;
    }
}
