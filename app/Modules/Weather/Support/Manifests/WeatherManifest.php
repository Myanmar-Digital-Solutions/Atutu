<?php

namespace App\Modules\Weather\Support\Manifests;

use App\Modules\MiniApps\Support\Bundle\BundleTier;
use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Shared\Support\LocationResolver;
use App\Modules\Users\Models\User;
use App\Modules\Weather\Console\Commands\MonitorHazards;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Natural hazard alerts and the forecast behind them, per area a member follows.
 */
final class WeatherManifest extends AbstractMiniAppModule
{
    protected string $slug = 'weather';

    protected string $name = 'Natural Disasters & Alerts';

    protected string $description = 'ငလျင်၊ ဆူနာမီ၊ မုန်တိုင်း၊ ရေကြီး၊ မြေပြစ်ကျနှင့် လေထုအရည်အသွေး သတိပေးချက်များ။';

    protected string $icon = 'warning';

    protected string $color = '#DC2626';

    protected int $position = 32;

    protected string $module = 'Weather';

    /**
     * Hazard maps and forecast charts are drawn from a canvas library no native screen
     * carries, and the whole app is read-only — the pair of facts that make it the first
     * candidate for a bundle the member downloads instead of an app update they defer.
     */
    protected string $delivery = BundleTier::WEB;

    public function __construct(private readonly LocationResolver $locations) {}

    public function consumes(): array
    {
        return ['notifications.send'];
    }

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'weather', label: 'Disaster report'),
            'alerts' => MiniAppLink::make('alerts', 'weather', ['area_id'], 'All alerts'),
        ];
    }

    public function relatedApps(): array
    {
        return ['trip-alerts', 'locations', 'tours'];
    }

    /**
     * The scheduled monitor leaves a per-city hazard count in cache, so this
     * stays a single cache read instead of five upstream feeds on the home screen.
     *
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $snapshot = Cache::get(MonitorHazards::CACHE_KEY);

        if (! is_array($snapshot)) {
            return null;
        }

        $row = $snapshot['cities'][$this->cityKey($user)] ?? null;

        if (! is_array($row)) {
            return null;
        }

        $alerts = (array) ($row['alerts'] ?? []);
        $total = (int) ($alerts['total'] ?? 0);
        $name = (string) ($row['name'] ?? 'Myanmar');

        if ($total === 0) {
            return $this->entry('No alerts · '.$name, StatusTone::POSITIVE);
        }

        $urgent = (int) ($alerts['danger'] ?? 0) + (int) ($alerts['warning'] ?? 0);

        return $this->entry(
            $this->count($total, 'alert').' · '.$name,
            $urgent > 0 ? StatusTone::WARNING : StatusTone::INFO,
        );
    }

    /**
     * Members carry a city name rather than a weather key, and an unknown city
     * falls back to the configured default instead of blanking the line.
     */
    private function cityKey(User $user): string
    {
        $city = Str::lower((string) $this->locations->cityForUser($user));
        $default = (string) config('weather.default_city', 'yangon');

        if ($city === '') {
            return $default;
        }

        foreach ((array) config('weather.cities', []) as $candidate) {
            if (Str::lower((string) $candidate['key']) === $city || Str::lower((string) $candidate['name']) === $city) {
                return (string) $candidate['key'];
            }
        }

        return $default;
    }
}
