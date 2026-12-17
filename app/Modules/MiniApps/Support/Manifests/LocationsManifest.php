<?php

namespace App\Modules\MiniApps\Support\Manifests;

use App\Modules\MiniApps\Models\Area;
use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\MiniAppSearch;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Shared\Support\GeoService;
use App\Modules\Shared\Support\LocationResolver;
use App\Modules\Users\Models\User;

/**
 * Township and area filter shared by the directory mini apps.
 */
final class LocationsManifest extends AbstractMiniAppModule
{
    protected string $slug = 'locations';

    protected string $name = 'Locations';

    protected string $description = 'Browse by township and area.';

    protected string $icon = 'place';

    protected string $color = '#0891B2';

    protected int $position = 8;

    protected string $module = 'MiniApps';

    public function __construct(
        private readonly LocationResolver $locations,
        private readonly GeoService $geo,
    ) {}

    /** The nearest area is only worth naming when it is reachable, not across the country. */
    private const NEARBY_LIMIT_KM = 25.0;

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'locations', label: 'Locations'),
            'area' => MiniAppLink::make('area', 'locations', ['id', 'area_id', 'slug'], label: 'Area'),
        ];
    }

    /**
     * @return list<MiniAppSearch>
     */
    public function searches(): array
    {
        return [
            MiniAppSearch::make(
                'areas',
                'Areas',
                Area::class,
                ['name', 'city'],
                'area',
                'name',
                ['area_id' => 'id', 'slug' => 'slug'],
                'city',
                'active',
            ),
        ];
    }

    public function entities(): array
    {
        return ['mini_app.area'];
    }

    public function relatedApps(): array
    {
        return ['nearby', 'businesses', 'bus-guide'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $center = $this->locations->forUser($user);

        if ($center->hasCoordinates()) {
            $nearest = Area::query()
                ->active()
                ->whereNotNull('latitude')
                ->whereNotNull('longitude')
                ->get(['id', 'name', 'latitude', 'longitude'])
                ->map(fn (Area $area): array => [
                    'area' => $area,
                    'km' => $this->geo->distanceKm(
                        $center->latitude,
                        $center->longitude,
                        (float) $area->latitude,
                        (float) $area->longitude,
                    ),
                ])
                ->sortBy('km')
                ->first();

            if ($nearest !== null && $nearest['km'] <= self::NEARBY_LIMIT_KM) {
                return $this->entry(
                    $nearest['area']->name.' · '.max(1, (int) round($nearest['km'])).' km',
                    StatusTone::NEUTRAL,
                );
            }
        }

        $count = Area::query()->active()->count();

        return $count > 0 ? $this->entry($this->count($count, 'area'), StatusTone::NEUTRAL) : null;
    }
}
