<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Devices\Models\DeviceLocation;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminLocationController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(Request $request): View
    {
        $stats = $this->overviewStats();

        $series = $this->dailySeries($request, 'device_locations', 'captured_at', 'COUNT(*)', 14);

        $screens = $this->topScreens(7);

        $recent = DeviceLocation::query()
            ->with(['user', 'device'])
            ->latest('captured_at')
            ->latest('id')
            ->limit(8)
            ->get();

        return view('admin.locations.index', compact('stats', 'series', 'screens', 'recent'));
    }

    public function map(Request $request): View
    {
        $screen = (string) $request->query('screen', 'all');

        $points = DeviceLocation::query()
            ->with('user')
            ->where('captured_at', '>=', now()->subDay())
            ->when($screen !== 'all' && $screen !== '', fn (Builder $query) => $query->where('screen', $screen));

        $stats = [
            'points' => (clone $points)->count(),
            'users' => (clone $points)->whereNotNull('user_id')->distinct()->count('user_id'),
            'devices' => (clone $points)->distinct()->count('device_id'),
        ];

        $mapPoints = (clone $points)
            ->latest('captured_at')
            ->limit(500)
            ->get()
            ->reverse()
            ->values()
            ->map(fn (DeviceLocation $location) => [
                'lat' => (float) $location->latitude,
                'lng' => (float) $location->longitude,
                'screen' => $location->screen ?: 'unknown',
                'user' => $location->user?->displayName(),
                'accuracy' => $location->accuracy,
                'at' => optional($location->captured_at)->toIso8601String(),
            ]);

        $screens = $this->screenOptions();

        return view('admin.locations.map', compact('mapPoints', 'screens', 'screen', 'stats'));
    }

    public function history(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $screen = (string) $request->query('screen', 'all');

        $locations = $this->filteredLocations($request, $search, $screen)
            ->latest('captured_at')
            ->latest('id')
            ->paginate(100)
            ->withQueryString();

        $screens = $this->screenOptions();
        $stats = $this->locationStats();

        return view('admin.locations.history', compact('locations', 'search', 'screen', 'screens', 'stats'));
    }

    public function screens(Request $request): View
    {
        $rows = DeviceLocation::query()
            ->selectRaw("COALESCE(screen, 'unknown') as screen_name")
            ->selectRaw('COUNT(*) as pings')
            ->selectRaw('COUNT(DISTINCT user_id) as users')
            ->selectRaw('COUNT(DISTINCT device_id) as devices')
            ->selectRaw('MAX(captured_at) as last_seen')
            ->groupByRaw("COALESCE(screen, 'unknown')")
            ->orderByDesc('pings');

        $this->applyDateRange($rows, $request, 'captured_at');

        $rows = $rows->paginate(100)->withQueryString();

        $stats = $this->locationStats();

        return view('admin.locations.screens', compact('rows', 'stats'));
    }

    public function devices(Request $request): View
    {
        $search = trim((string) $request->query('q'));

        $latest = DeviceLocation::query()
            ->selectRaw('MAX(id) as id')
            ->groupBy('device_id')
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->whereHas('device', function (Builder $query) use ($search): void {
                        $query->where('install_id', 'like', "%{$search}%")
                            ->orWhere('device_name', 'like', "%{$search}%");
                    })->orWhereHas('user', fn (Builder $query) => $query->matchingSearch($search));
                });
            });

        $this->applyDateRange($latest, $request, 'captured_at');

        $locations = DeviceLocation::query()
            ->with(['user', 'device'])
            ->whereIn('id', $latest)
            ->orderByDesc('captured_at')
            ->paginate(100)
            ->withQueryString();

        $stats = $this->locationStats();

        return view('admin.locations.devices', compact('locations', 'search', 'stats'));
    }

    public function reports(Request $request): View
    {
        $base = DeviceLocation::query();
        $this->applyDateRange($base, $request, 'captured_at');

        $summary = (clone $base)
            ->selectRaw('COUNT(*) as pings')
            ->selectRaw('COUNT(DISTINCT user_id) as users')
            ->selectRaw('COUNT(DISTINCT device_id) as devices')
            ->selectRaw('COUNT(DISTINCT screen) as screens')
            ->selectRaw('AVG(accuracy) as accuracy')
            ->first();

        $topScreens = (clone $base)
            ->selectRaw("COALESCE(screen, 'unknown') as label")
            ->selectRaw('COUNT(*) as total')
            ->groupByRaw("COALESCE(screen, 'unknown')")
            ->orderByDesc('total')
            ->limit(10)
            ->get()
            ->map(fn ($row) => ['label' => $row->label, 'value' => (int) $row->total]);

        $topIps = (clone $base)
            ->whereNotNull('ip_address')
            ->selectRaw('ip_address as label')
            ->selectRaw('COUNT(*) as total')
            ->groupBy('ip_address')
            ->orderByDesc('total')
            ->limit(10)
            ->get()
            ->map(fn ($row) => ['label' => $row->label, 'value' => (int) $row->total]);

        $series = $this->dailySeries($request, 'device_locations', 'captured_at', 'COUNT(*)', 14);

        return view('admin.locations.reports', compact('summary', 'topScreens', 'topIps', 'series'));
    }

    public function exportList(Request $request, AuditLogger $audit): StreamedResponse
    {
        $search = trim((string) $request->query('q'));
        $screen = (string) $request->query('screen', 'all');

        $rows = $this->filteredLocations($request, $search, $screen)
            ->with(['user', 'device'])
            ->orderByDesc('captured_at')
            ->orderByDesc('id')
            ->cursor()
            ->map(fn (DeviceLocation $location) => [
                $location->id,
                $location->user?->displayName(),
                $location->user_id,
                $location->device?->install_id,
                $location->screen,
                $location->latitude,
                $location->longitude,
                $location->accuracy,
                $location->ip_address,
                optional($location->captured_at)->toDateTimeString(),
            ]);

        $audit->log('admin.locations_exported', $request->user(), null, [
            'screen' => $screen,
            'search' => $search,
        ]);

        return $this->csvDownload(
            'atutu-locations-'.now()->format('Ymd-His').'.csv',
            ['ID', 'Member', 'Member ID', 'Install ID', 'Screen', 'Latitude', 'Longitude', 'Accuracy (m)', 'IP', 'Captured at'],
            $rows,
        );
    }

    /**
     * @return array{today: int, users_today: int, devices_today: int, last_hour: int}
     */
    private function overviewStats(): array
    {
        $today = now()->startOfDay();

        return [
            'today' => DeviceLocation::query()->where('captured_at', '>=', $today)->count(),
            'users_today' => DeviceLocation::query()
                ->where('captured_at', '>=', $today)
                ->whereNotNull('user_id')
                ->distinct()
                ->count('user_id'),
            'devices_today' => DeviceLocation::query()
                ->where('captured_at', '>=', $today)
                ->distinct()
                ->count('device_id'),
            'last_hour' => DeviceLocation::query()
                ->where('captured_at', '>=', now()->subHour())
                ->count(),
        ];
    }

    /**
     * @return Collection<string, int>
     */
    private function topScreens(int $days): Collection
    {
        return DeviceLocation::query()
            ->where('captured_at', '>=', now()->subDays($days))
            ->whereNotNull('screen')
            ->where('screen', '<>', '')
            ->selectRaw('screen, COUNT(*) as total')
            ->groupBy('screen')
            ->orderByDesc('total')
            ->limit(8)
            ->pluck('total', 'screen')
            ->map(fn ($total) => (int) $total);
    }

    /**
     * @return Collection<int, string>
     */
    private function screenOptions(): Collection
    {
        return DeviceLocation::query()
            ->whereNotNull('screen')
            ->where('screen', '<>', '')
            ->distinct()
            ->orderBy('screen')
            ->limit(60)
            ->pluck('screen');
    }

    private function filteredLocations(Request $request, string $search, string $screen): Builder
    {
        $query = DeviceLocation::query()
            ->with(['user', 'device'])
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('screen', 'like', "%{$search}%")
                        ->orWhere('ip_address', 'like', "%{$search}%")
                        ->orWhereHas('device', function (Builder $query) use ($search): void {
                            $query->where('install_id', 'like', "%{$search}%")
                                ->orWhere('device_name', 'like', "%{$search}%");
                        })
                        ->orWhereHas('user', function (Builder $query) use ($search): void {
                            $query->matchingSearch($search);
                        });
                });
            })
            ->when($screen !== 'all' && $screen !== '', fn (Builder $query) => $query->where('screen', $screen));

        return $this->applyDateRange($query, $request, 'captured_at');
    }

    /**
     * @return array{pings: int, users: int, devices: int, screens: int}
     */
    private function locationStats(): array
    {
        $row = DeviceLocation::query()
            ->selectRaw('COUNT(*) as pings')
            ->selectRaw('COUNT(DISTINCT user_id) as users')
            ->selectRaw('COUNT(DISTINCT device_id) as devices')
            ->selectRaw('COUNT(DISTINCT screen) as screens')
            ->first();

        return [
            'pings' => (int) ($row->pings ?? 0),
            'users' => (int) ($row->users ?? 0),
            'devices' => (int) ($row->devices ?? 0),
            'screens' => (int) ($row->screens ?? 0),
        ];
    }
}
