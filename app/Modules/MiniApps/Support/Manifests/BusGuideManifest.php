<?php

namespace App\Modules\MiniApps\Support\Manifests;

use App\Modules\MiniApps\Models\BusRoute;
use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\MiniAppSearch;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Support\Money;

/**
 * YBS lines, stops and fares around Yangon.
 */
final class BusGuideManifest extends AbstractMiniAppModule
{
    protected string $slug = 'bus-guide';

    protected string $name = 'Bus Guide';

    protected string $description = 'How to ride YBS buses around Yangon.';

    protected string $icon = 'bus';

    protected string $color = '#2563EB';

    protected int $position = 9;

    protected string $module = 'MiniApps';

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'bus-guide', label: 'Bus Guide'),
            'routes' => MiniAppLink::make('routes', 'bus-routes', label: 'Bus lines'),
            'route' => MiniAppLink::make('route', 'bus-route', ['id', 'bus_route_id'], label: 'Bus line'),
            'planner' => MiniAppLink::make('planner', 'bus-plan', label: 'Trip planner'),
        ];
    }

    /**
     * @return list<MiniAppSearch>
     */
    public function searches(): array
    {
        return [
            MiniAppSearch::make(
                'routes',
                'Bus routes',
                BusRoute::class,
                ['line_number', 'origin', 'destination', 'notes'],
                'route',
                'origin',
                ['bus_route_id' => 'id'],
                'destination',
                'active',
            ),
        ];
    }

    public function entities(): array
    {
        return ['mini_app.bus_route'];
    }

    public function relatedApps(): array
    {
        return ['taxi', 'trip-alerts', 'locations'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $routes = BusRoute::query()->active();
        $count = (clone $routes)->count();

        if ($count === 0) {
            return null;
        }

        $fare = (clone $routes)
            ->whereNotNull('fare')
            ->where('fare', '>', 0)
            ->min('fare');

        $label = $this->count($count, 'route');

        if ($fare !== null) {
            $label .= ' from '.Money::price((int) $fare);
        }

        return $this->entry($label, StatusTone::NEUTRAL);
    }
}
