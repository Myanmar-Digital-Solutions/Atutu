<?php

namespace App\Modules\TripAlerts\Support\Manifests;

use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\NotificationRoute;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\TripAlerts\Models\TripAlert;
use App\Modules\Users\Models\User;

/**
 * "Wake me when we're close" alerts, whoever is driving.
 *
 * A taxi ride, a bus route or a friend's shared journey all arrive here as an alert,
 * which is why the ride mini apps publish `taxi.ride` and `mini_app.bus_route`
 * entities instead of owning a tracker of their own.
 */
final class TripAlertsManifest extends AbstractMiniAppModule
{
    protected string $slug = 'trip-alerts';

    protected string $name = 'Trip Alerts';

    protected string $description = 'Get a reminder as you approach or reach your destination by taxi, bus or any other ride.';

    protected string $icon = 'notifications_active';

    protected string $color = '#0891B2';

    protected int $position = 38;

    protected string $module = 'TripAlerts';

    public function consumes(): array
    {
        return ['notifications.send', 'chat.share', 'taxi.ride'];
    }

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'trip-alerts', label: 'Trip Alerts'),
            'alert' => MiniAppLink::make('alert', 'trip-alerts', [
                'trip_alert_id',
                'context',
                'audience',
                'source_type',
                'source_id',
                'counterparty_user_id',
                'transport',
                'destination_label',
            ], label: 'Trip alert'),
            'trip' => MiniAppLink::make('trip', 'trip-alerts', [
                'trip_alert_id',
                'ride_id',
                'transport',
                'destination_label',
            ], label: 'Trip'),
        ];
    }

    /**
     * @return list<NotificationRoute>
     */
    public function notifications(): array
    {
        return [
            NotificationRoute::prefixed('trip.', 'trip-alerts.trip', [
                'trip_alert_id',
                'ride_id',
                'transport',
                'destination_label',
            ]),
            NotificationRoute::prefixed('alert.', 'trip-alerts.alert', [
                'trip_alert_id',
                'context',
                'audience',
                'source_type',
                'source_id',
                'counterparty_user_id',
                'transport',
                'destination_label',
            ]),
        ];
    }

    public function entities(): array
    {
        return ['trip_alert.alert'];
    }

    public function relatedApps(): array
    {
        return ['taxi', 'bus-guide', 'weather'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $count = TripAlert::query()
            ->where('user_id', $user->id)
            ->where('status', TripAlert::STATUS_ACTIVE)
            ->count();

        return $count > 0 ? $this->entry($count.' active', StatusTone::ACTIVE, $count) : null;
    }
}
