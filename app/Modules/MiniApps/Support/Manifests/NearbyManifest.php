<?php

namespace App\Modules\MiniApps\Support\Manifests;

use App\Modules\MiniApps\Models\Business;
use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Shared\Support\GeoService;
use App\Modules\Shared\Support\LocationResolver;
use App\Modules\Users\Models\User;

/**
 * Places within reach, using the device location the member already shared.
 */
final class NearbyManifest extends AbstractMiniAppModule
{
    protected string $slug = 'nearby';

    protected string $name = 'Nearby';

    protected string $description = 'Discover places close to you.';

    protected string $icon = 'near_me';

    protected string $color = '#1ABC9C';

    protected int $position = 6;

    protected string $module = 'MiniApps';

    /** Radius the tile counts, matching the app's default nearby search. */
    private const RADIUS_KM = 5.0;

    public function __construct(
        private readonly LocationResolver $locations,
        private readonly GeoService $geo,
    ) {}

    public function consumes(): array
    {
        return ['chat.share'];
    }

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'nearby', label: 'Nearby'),
            'business' => MiniAppLink::make('business', 'business', ['id', 'vendor_id'], label: 'Place'),
        ];
    }

    public function relatedApps(): array
    {
        return ['businesses', 'promotions', 'locations'];
    }

    public function statusFor(User $user): ?array
    {
        $center = $this->locations->forUser($user);

        if (! $center->hasCoordinates()) {
            return null;
        }

        $bounds = $this->geo->boundingBox($center->latitude, $center->longitude, self::RADIUS_KM);

        $count = Business::query()
            ->active()
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->whereBetween('latitude', [$bounds['min_lat'], $bounds['max_lat']])
            ->whereBetween('longitude', [$bounds['min_lng'], $bounds['max_lng']])
            ->limit(500)
            ->get(['id', 'latitude', 'longitude'])
            ->filter(fn (Business $business): bool => $this->geo->distanceKm(
                $center->latitude,
                $center->longitude,
                (float) $business->latitude,
                (float) $business->longitude,
            ) <= self::RADIUS_KM)
            ->count();

        return $this->entry(
            $count > 0 ? $this->count($count, 'place').' within 5 km' : 'No places within 5 km',
            StatusTone::NEUTRAL,
        );
    }
}
