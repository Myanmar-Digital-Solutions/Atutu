<?php

namespace App\Http\Controllers\Admin;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Weather\Support\HazardCatalog;
use App\Modules\Weather\Support\HazardFeeds;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AdminWeatherController extends Controller
{
    public function index(Request $request): View
    {
        $cities = collect(config('weather.cities', []))
            ->map(fn (array $city) => [
                'key' => (string) ($city['key'] ?? ''),
                'name' => (string) ($city['name'] ?? ''),
                'myanmar' => (string) ($city['myanmar'] ?? ''),
                'latitude' => (float) ($city['latitude'] ?? 0),
                'longitude' => (float) ($city['longitude'] ?? 0),
            ])
            ->values();

        $status = [
            'sample_fallback' => (bool) config('weather.sample_fallback', true),
            'default_city' => (string) config('weather.default_city', 'yangon'),
            'cache_ttl' => (int) config('weather.cache_ttl', 900),
            'sample_ttl' => (int) config('weather.sample_ttl', 60),
            'timeout' => (int) config('weather.timeout', 8),
            'cache_store' => (string) config('cache.default', 'file'),
            'provider' => 'Open-Meteo',
        ];

        $thresholds = (array) config('weather.thresholds', []);

        $labels = [
            'heavy_rain_mm' => 'Heavy rain (mm)',
            'short_rain_mm' => 'Short heavy rain (mm)',
            'strong_wind_kmh' => 'Strong wind (km/h)',
            'heat_c' => 'Extreme heat (°C)',
            'flood_3day_mm' => 'Flood risk, 3-day rain (mm)',
            'cold_c' => 'Cold snap (°C)',
            'thunderstorm_probability' => 'Thunderstorm chance (%)',
            'cyclone_kmh' => 'Cyclone-force wind (km/h)',
            'storm_watch_kmh' => 'Severe gale watch (km/h)',
        ];

        $thresholdRows = collect($labels)
            ->map(fn (string $label, string $key) => [
                'key' => $key,
                'label' => $label,
                'value' => $thresholds[$key] ?? null,
            ])
            ->values();

        // The panel never calls home, so coverage here can only reflect the switches.
        $statuses = HazardFeeds::configuredStatuses();

        $feeds = collect(HazardFeeds::report($statuses))
            ->map(fn (array $feed): array => [
                'label' => $feed['label'],
                'hazards' => implode(', ', array_map(HazardCatalog::label(...), $feed['hazards'])),
                'enabled' => $feed['status'] !== HazardFeeds::DISABLED,
            ])
            ->values();

        $coverage = collect(HazardFeeds::coverage($statuses));

        return view('admin.weather.index', compact('cities', 'status', 'thresholdRows', 'feeds', 'coverage'));
    }
}
