<?php

namespace App\Modules\Taxi\Support\Manifests;

use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\NotificationRoute;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Taxi\Models\TaxiRide;
use App\Modules\Users\Models\User;

/**
 * On-demand rides, and the trip the trip-alert mini app watches over.
 */
final class TaxiManifest extends AbstractMiniAppModule
{
    protected string $slug = 'taxi';

    protected string $name = 'Taxi';

    protected string $description = 'Book a car, bike or premium ride on demand.';

    protected string $icon = 'local_taxi';

    protected string $color = '#F5A623';

    protected int $position = 23;

    protected string $module = 'Taxi';

    protected bool $financial = true;

    public function provides(): array
    {
        return ['taxi.ride'];
    }

    public function consumes(): array
    {
        return ['wallet.charge', 'wallet.refund', 'chat.share', 'notifications.send', 'rewards.award'];
    }

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'taxi', label: 'Taxi'),
            'ride' => MiniAppLink::make('ride', 'taxi-ride', ['id', 'ride_id'], label: 'Your ride'),
            'tracker' => MiniAppLink::make('tracker', 'taxi', ['ride_id', 'ride_code', 'status', 'driver_id'], label: 'Ride status'),
        ];
    }

    /**
     * @return list<NotificationRoute>
     */
    public function notifications(): array
    {
        return [
            NotificationRoute::prefixed('taxi.', 'taxi.tracker', ['ride_id', 'ride_code', 'status', 'driver_id']),
        ];
    }

    public function entities(): array
    {
        return ['taxi.ride'];
    }

    public function relatedApps(): array
    {
        return ['trip-alerts', 'wallet', 'bus-guide'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $ride = TaxiRide::query()
            ->where('rider_id', $user->id)
            ->active()
            ->latest('id')
            ->first();

        if ($ride === null) {
            return null;
        }

        $label = match ((string) $ride->status) {
            TaxiRide::STATUS_SCHEDULED => 'Ride scheduled',
            TaxiRide::STATUS_SEARCHING => 'Finding a driver',
            TaxiRide::STATUS_ASSIGNED => 'Driver assigned',
            TaxiRide::STATUS_ARRIVED => 'Driver arrived',
            TaxiRide::STATUS_IN_PROGRESS => 'Ride in progress',
            default => 'Ride active',
        };

        return $this->entry($label, StatusTone::ACTIVE);
    }
}
