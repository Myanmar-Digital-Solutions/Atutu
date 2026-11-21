<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Devices\Models\Device;
use App\Modules\Devices\Models\DeviceEvent;
use App\Modules\Devices\Models\DeviceLocation;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminDeviceController extends Controller
{
    use InteractsWithAdminPanel;

    /**
     * @var array<string, array{title: string, heading: string, subheading: string, state: string, route: string}>
     */
    private const SECTIONS = [
        'all' => [
            'title' => 'Devices',
            'heading' => 'All installs',
            'subheading' => 'Every app install, its owner and last activity',
            'state' => 'all',
            'route' => 'admin.devices.installs',
        ],
        'claimed' => [
            'title' => 'Claimed devices',
            'heading' => 'Claimed devices',
            'subheading' => 'Installs linked to a signed-in user',
            'state' => 'claimed',
            'route' => 'admin.devices.claimed',
        ],
        'anonymous' => [
            'title' => 'Anonymous devices',
            'heading' => 'Anonymous devices',
            'subheading' => 'Installs that have not been claimed by a user',
            'state' => 'anonymous',
            'route' => 'admin.devices.anonymous',
        ],
        'active' => [
            'title' => 'Active devices',
            'heading' => 'Active in the last 24 hours',
            'subheading' => 'Installs seen since yesterday',
            'state' => 'active',
            'route' => 'admin.devices.active',
        ],
        'uninstalled' => [
            'title' => 'Uninstalled devices',
            'heading' => 'Uninstalled devices',
            'subheading' => 'Installs that churned and sent an uninstall',
            'state' => 'uninstalled',
            'route' => 'admin.devices.uninstalled',
        ],
    ];

    public function index(Request $request): View
    {
        $stats = $this->stats();
        $series = $this->dailySeries($request, 'devices', 'created_at', 'COUNT(*)', 14);

        $recentDevices = Device::query()
            ->with('user')
            ->withCount('events')
            ->orderByDesc('id')
            ->take(8)
            ->get();

        $topVersions = Device::query()
            ->whereNotNull('app_version')
            ->selectRaw('app_version, COUNT(*) as total')
            ->groupBy('app_version')
            ->orderByDesc('total')
            ->limit(6)
            ->get();

        $eventNames = DeviceEvent::query()
            ->where('occurred_at', '>=', now()->subDays(7))
            ->selectRaw('name, COUNT(*) as total')
            ->groupBy('name')
            ->orderByDesc('total')
            ->limit(6)
            ->get();

        return view('admin.devices.index', compact('stats', 'series', 'recentDevices', 'topVersions', 'eventNames'));
    }

    public function installs(Request $request): View
    {
        return $this->directory($request, 'all');
    }

    public function claimed(Request $request): View
    {
        return $this->directory($request, 'claimed');
    }

    public function anonymous(Request $request): View
    {
        return $this->directory($request, 'anonymous');
    }

    public function active(Request $request): View
    {
        return $this->directory($request, 'active');
    }

    public function uninstalled(Request $request): View
    {
        return $this->directory($request, 'uninstalled');
    }

    public function events(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $eventName = (string) $request->query('event', 'all');

        $events = $this->applyDateRange(
            DeviceEvent::query()
                ->with(['device.user', 'user'])
                ->when($search !== '', fn (Builder $query) => $query->where(function (Builder $query) use ($search): void {
                    $query->where('name', 'like', '%'.$search.'%')
                        ->orWhere('ip_address', 'like', '%'.$search.'%')
                        ->orWhereHas('device', function (Builder $query) use ($search): void {
                            $query->where('install_id', 'like', '%'.$search.'%')
                                ->orWhere('device_name', 'like', '%'.$search.'%');
                        });
                }))
                ->when($eventName !== 'all', fn (Builder $query) => $query->where('name', $eventName)),
            $request,
            'occurred_at',
        )
            ->latest('occurred_at')
            ->latest('id')
            ->paginate(40)
            ->withQueryString();

        $names = DeviceEvent::query()
            ->where('occurred_at', '>=', now()->subDays(30))
            ->selectRaw('name, COUNT(*) as total')
            ->groupBy('name')
            ->orderByDesc('total')
            ->pluck('total', 'name')
            ->map(fn ($total) => (int) $total);

        $eventStats = [
            'total' => DeviceEvent::query()->count(),
            'today' => DeviceEvent::query()->where('occurred_at', '>=', now()->startOfDay())->count(),
            'names' => $names->count(),
            'devices_7d' => DeviceEvent::query()
                ->where('occurred_at', '>=', now()->subDays(7))
                ->distinct()
                ->count('device_id'),
        ];

        return view('admin.devices.events', compact('events', 'names', 'eventStats', 'search', 'eventName'));
    }

    public function exportList(Request $request, AuditLogger $audit): StreamedResponse
    {
        $search = trim((string) $request->query('q'));
        $platform = (string) $request->query('platform', 'all');
        $state = (string) $request->query('state', 'all');
        $version = trim((string) $request->query('version'));

        $rows = $this->filteredDevices($request, $search, $platform, $state, $version)
            ->orderByDesc('id')
            ->cursor()
            ->map(fn (Device $device) => [
                $device->id,
                $device->install_id,
                $device->user?->displayName(),
                $device->user_id,
                $device->platform,
                $device->device_name,
                $device->manufacturer,
                $device->device_model,
                $device->os_version,
                $device->app_version,
                $device->app_build,
                (int) $device->events_count,
                $device->uninstalled_at ? 'uninstalled' : ($device->user_id ? 'claimed' : 'anonymous'),
                optional($device->first_seen_at)->toDateTimeString(),
                optional($device->last_seen_at)->toDateTimeString(),
            ]);

        $audit->log('admin.devices_exported', $request->user(), null, [
            'platform' => $platform,
            'state' => $state,
        ]);

        return $this->csvDownload(
            'atutu-devices-'.now()->format('Ymd-His').'.csv',
            ['ID', 'Install ID', 'Owner', 'Owner ID', 'Platform', 'Device', 'Manufacturer', 'Model', 'OS', 'App version', 'Build', 'Events', 'State', 'First seen', 'Last seen'],
            $rows,
        );
    }

    public function show(Request $request, Device $device): View
    {
        $device->load(['user', 'installLocation']);

        $search = trim((string) $request->query('q'));
        $eventName = (string) $request->query('event', 'all');
        $from = $this->parseDate($request->query('from'));
        $to = $this->parseDate($request->query('to'));

        $events = $device->events()
            ->when($search !== '', fn (Builder $query) => $query->where(function (Builder $query) use ($search): void {
                $query->where('name', 'like', '%'.$search.'%')
                    ->orWhere('ip_address', 'like', '%'.$search.'%');
            }))
            ->when($eventName !== 'all', fn (Builder $query) => $query->where('name', $eventName))
            ->when($from !== null, fn (Builder $query) => $query->where('occurred_at', '>=', $from->startOfDay()))
            ->when($to !== null, fn (Builder $query) => $query->where('occurred_at', '<=', $to->endOfDay()))
            ->latest('occurred_at')
            ->latest('id')
            ->paginate(30)
            ->withQueryString();

        $counts = $device->events()
            ->selectRaw('name, COUNT(*) as total')
            ->groupBy('name')
            ->orderByDesc('total')
            ->pluck('total', 'name')
            ->map(fn ($total) => (int) $total);

        $locationStats = [
            'total' => $device->locations()->count(),
            'latest' => $device->locations()->latest('captured_at')->first(),
        ];

        return view('admin.devices.show', compact('device', 'events', 'counts', 'locationStats', 'search', 'eventName', 'from', 'to'));
    }

    private function directory(Request $request, string $section): View
    {
        $config = self::SECTIONS[$section];

        $search = trim((string) $request->query('q'));
        $platform = (string) $request->query('platform', 'all');
        $version = trim((string) $request->query('version'));

        if (! in_array($platform, ['all', 'android', 'ios', 'web'], true)) {
            $platform = 'all';
        }

        [$sort] = $this->resolveSort($request, [
            'newest' => 'created_at',
            'oldest' => 'created_at',
            'last_seen' => 'last_seen_at',
            'events' => 'events_count',
        ], 'last_seen');

        $devices = $this->filteredDevices($request, $search, $platform, $config['state'], $version)
            ->when($sort === 'events', fn (Builder $q) => $q->orderBy('events_count', 'desc'))
            ->when($sort === 'oldest', fn (Builder $q) => $q->orderBy('created_at', 'asc'))
            ->when($sort === 'newest', fn (Builder $q) => $q->orderByDesc('created_at'))
            ->when($sort === 'last_seen', fn (Builder $q) => $q->orderByDesc('last_seen_at'))
            ->orderByDesc('id')
            ->paginate(25)
            ->withQueryString();

        $versions = Device::query()
            ->whereNotNull('app_version')
            ->distinct()
            ->orderByDesc('app_version')
            ->limit(30)
            ->pluck('app_version');

        $stats = $this->stats();
        $series = $this->dailySeries($request, 'devices', 'created_at', 'COUNT(*)', 14);

        return view('admin.devices.list', compact(
            'devices',
            'search',
            'platform',
            'version',
            'versions',
            'sort',
            'stats',
            'series',
            'section',
            'config',
        ));
    }

    /**
     * @return array<string, int>
     */
    private function stats(): array
    {
        return [
            'total' => Device::query()->count(),
            'claimed' => Device::query()->whereNotNull('user_id')->whereNull('uninstalled_at')->count(),
            'anonymous' => Device::query()->whereNull('user_id')->whereNull('uninstalled_at')->count(),
            'uninstalled' => Device::query()->whereNotNull('uninstalled_at')->count(),
            'active_24h' => Device::query()->where('last_seen_at', '>=', now()->subDay())->whereNull('uninstalled_at')->count(),
            'android' => Device::query()->where('platform', 'android')->count(),
            'ios' => Device::query()->where('platform', 'ios')->count(),
            'web' => Device::query()->where('platform', 'web')->count(),
        ];
    }

    private function filteredDevices(Request $request, string $search, string $platform, string $state, string $version): Builder
    {
        $query = Device::query()
            ->with(['user', 'installLocation'])
            ->withCount('events')
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('install_id', 'like', "%{$search}%")
                        ->orWhere('device_name', 'like', "%{$search}%")
                        ->orWhere('device_model', 'like', "%{$search}%")
                        ->orWhere('manufacturer', 'like', "%{$search}%")
                        ->orWhereHas('user', function (Builder $query) use ($search): void {
                            $query->matchingSearch($search);
                        });
                });
            })
            ->when($platform !== 'all', fn (Builder $query) => $query->where('platform', $platform))
            ->when($version !== '', fn (Builder $query) => $query->where('app_version', $version))
            ->when($state === 'claimed', fn (Builder $query) => $query->whereNotNull('user_id')->whereNull('uninstalled_at'))
            ->when($state === 'anonymous', fn (Builder $query) => $query->whereNull('user_id')->whereNull('uninstalled_at'))
            ->when($state === 'active', fn (Builder $query) => $query->where('last_seen_at', '>=', now()->subDay())->whereNull('uninstalled_at'))
            ->when($state === 'uninstalled', fn (Builder $query) => $query->whereNotNull('uninstalled_at'));

        return $this->applyDateRange($query, $request, 'created_at');
    }
}
