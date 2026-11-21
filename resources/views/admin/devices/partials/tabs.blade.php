@php
    $deviceCounts = \App\Modules\Devices\Models\Device::query()
        ->selectRaw('COUNT(*) as total')
        ->selectRaw('SUM(CASE WHEN user_id IS NOT NULL AND uninstalled_at IS NULL THEN 1 ELSE 0 END) as claimed')
        ->selectRaw('SUM(CASE WHEN user_id IS NULL AND uninstalled_at IS NULL THEN 1 ELSE 0 END) as anonymous')
        ->selectRaw('SUM(CASE WHEN uninstalled_at IS NOT NULL THEN 1 ELSE 0 END) as uninstalled')
        ->selectRaw('SUM(CASE WHEN last_seen_at >= ? AND uninstalled_at IS NULL THEN 1 ELSE 0 END) as active_24h', [now()->subDay()])
        ->first();

    $deviceTabs = [
        ['route' => 'admin.devices.index', 'label' => 'Overview', 'active' => request()->routeIs('admin.devices.index'), 'count' => null],
        ['route' => 'admin.devices.installs', 'label' => 'Installs', 'active' => request()->routeIs(['admin.devices.installs', 'admin.devices.show']), 'count' => (int) ($deviceCounts->total ?? 0)],
        ['route' => 'admin.devices.claimed', 'label' => 'Claimed', 'active' => request()->routeIs('admin.devices.claimed'), 'count' => (int) ($deviceCounts->claimed ?? 0)],
        ['route' => 'admin.devices.active', 'label' => 'Active 24h', 'active' => request()->routeIs('admin.devices.active'), 'count' => (int) ($deviceCounts->active_24h ?? 0)],
        ['route' => 'admin.devices.anonymous', 'label' => 'Anonymous', 'active' => request()->routeIs('admin.devices.anonymous'), 'count' => (int) ($deviceCounts->anonymous ?? 0)],
        ['route' => 'admin.devices.uninstalled', 'label' => 'Uninstalled', 'active' => request()->routeIs('admin.devices.uninstalled'), 'count' => (int) ($deviceCounts->uninstalled ?? 0)],
        ['route' => 'admin.devices.events', 'label' => 'Events', 'active' => request()->routeIs('admin.devices.events'), 'count' => null],
        ['route' => 'admin.locations.devices', 'label' => 'Locations', 'active' => request()->routeIs('admin.locations.devices'), 'count' => null],
        ['route' => 'admin.devices.settings', 'label' => 'Settings', 'active' => request()->routeIs('admin.devices.settings'), 'count' => null],
    ];
@endphp

<nav class="tabs" aria-label="Device sections">
    @foreach ($deviceTabs as $tab)
        <a class="tab {{ $tab['active'] ? 'is-active' : '' }}" href="{{ route($tab['route']) }}">
            {{ $tab['label'] }}
            @if ($tab['count'] !== null && (int) $tab['count'] > 0)
                <span class="tab-count">{{ number_format((int) $tab['count']) }}</span>
            @endif
        </a>
    @endforeach
</nav>
