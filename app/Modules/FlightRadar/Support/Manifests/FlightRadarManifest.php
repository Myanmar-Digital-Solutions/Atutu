<?php

namespace App\Modules\FlightRadar\Support\Manifests;

use App\Modules\FlightRadar\Services\OpenSkyService;
use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Users\Models\User;

/**
 * Live aircraft positions over the areas members actually travel through.
 */
final class FlightRadarManifest extends AbstractMiniAppModule
{
    protected string $slug = 'flight-radar';

    protected string $name = 'Flight Radar';

    protected string $description = 'ပျံသန်းနေသော လေယာဉ်များ၏ တည်နေရာ၊ အမြင့်နှင့် အလျင်။';

    protected string $icon = 'near_me';

    protected string $color = '#0C4A6E';

    protected int $position = 40;

    protected string $module = 'FlightRadar';

    public function __construct(private readonly OpenSkyService $radar) {}

    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'flight-radar', [], 'Radar'),
            'zone' => MiniAppLink::make('zone', 'flight-radar', ['zone'], 'Watch area'),
        ];
    }

    public function relatedApps(): array
    {
        return ['trip-alerts', 'locations', 'tours', 'taxi'];
    }

    /**
     * Only the cached radar picture is reported: the feed's quota is too tight to
     * spend on a tile, and an empty summary is better than a made-up count.
     *
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $summary = $this->radar->cachedSummary();

        if ($summary === null || $summary['count'] <= 0) {
            return null;
        }

        if ($summary['source'] === 'sample') {
            return $this->entry('Radar sample', StatusTone::NEUTRAL);
        }

        $age = $summary['observed_at_unix'] > 0
            ? max(0, now()->getTimestamp() - $summary['observed_at_unix'])
            : 0;

        return $this->entry(
            $this->count($summary['count'], 'aircraft').' live',
            $age <= 300 ? StatusTone::ACTIVE : StatusTone::NEUTRAL,
        );
    }
}
