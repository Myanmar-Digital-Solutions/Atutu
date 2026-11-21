<?php

namespace App\Modules\Weather\Console\Commands;

use App\Modules\Weather\Services\DisasterReportService;
use App\Modules\Weather\Services\WeatherService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Keeps one compact hazard summary per configured city warm.
 *
 * The launcher asks for a status line every time the home screen opens; fetching
 * five upstream feeds inside that request would make the tile the slowest thing
 * on the page. This command pays that cost on a schedule instead, and the tile
 * only reads the cache it leaves behind.
 */
class MonitorHazards extends Command
{
    public const CACHE_KEY = 'weather:monitor:v1';

    protected $signature = 'weather:monitor {--city=* : Only refresh these city keys}';

    protected $description = 'Refresh cached hazard summaries for the Weather tile';

    public function handle(WeatherService $weather, DisasterReportService $disasters): int
    {
        if (! (bool) config('weather.monitor.enabled', true)) {
            $this->warn('Hazard monitoring is disabled.');

            return self::SUCCESS;
        }

        $cities = $weather->cities();
        $requested = array_values(array_filter((array) $this->option('city')));

        if ($requested !== []) {
            $cities = array_values(array_filter(
                $cities,
                static fn (array $city): bool => in_array($city['key'], $requested, true),
            ));
        }

        $snapshot = Cache::get(self::CACHE_KEY);
        $snapshot = is_array($snapshot) ? $snapshot : [];
        $snapshot['cities'] = (array) ($snapshot['cities'] ?? []);

        $refreshed = 0;

        foreach ($cities as $city) {
            try {
                $report = $disasters->forCity($city['key']);
            } catch (\Throwable $exception) {
                // Keep the previous entry: a failed refresh must not blank the tile.
                report($exception);

                continue;
            }

            $summary = (array) ($report['alert_summary'] ?? []);

            $snapshot['cities'][$city['key']] = [
                'name' => $city['name'],
                'alerts' => [
                    'danger' => (int) ($summary['danger'] ?? 0),
                    'warning' => (int) ($summary['warning'] ?? 0),
                    'watch' => (int) ($summary['watch'] ?? 0),
                    'total' => (int) ($summary['total'] ?? 0),
                ],
                'source' => (string) ($report['source'] ?? 'unknown'),
                'updated_at' => now()->toIso8601String(),
            ];

            $refreshed++;
        }

        $snapshot['generated_at'] = now()->toIso8601String();

        Cache::put(self::CACHE_KEY, $snapshot, (int) config('weather.monitor.cache_ttl', 3600));

        $this->info("Refreshed {$refreshed} of ".count($cities).' hazard summaries.');

        return self::SUCCESS;
    }
}
