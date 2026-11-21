@php
    $locationPingsLastHour = \App\Modules\Devices\Models\DeviceLocation::query()
        ->where('captured_at', '>=', now()->subHour())
        ->count();

    $locationTabs = [
        ['route' => 'admin.locations.index', 'label' => 'Overview', 'active' => request()->routeIs('admin.locations.index'), 'count' => null],
        ['route' => 'admin.locations.map', 'label' => 'Live map', 'active' => request()->routeIs('admin.locations.map'), 'count' => $locationPingsLastHour],
        ['route' => 'admin.locations.history', 'label' => 'History', 'active' => request()->routeIs('admin.locations.history'), 'count' => null],
        ['route' => 'admin.locations.screens', 'label' => 'Screens', 'active' => request()->routeIs('admin.locations.screens'), 'count' => null],
        ['route' => 'admin.locations.devices', 'label' => 'Devices', 'active' => request()->routeIs('admin.locations.devices'), 'count' => null],
        ['route' => 'admin.locations.reports', 'label' => 'Reports', 'active' => request()->routeIs('admin.locations.reports'), 'count' => null],
        ['route' => 'admin.locations.settings', 'label' => 'Settings', 'active' => request()->routeIs('admin.locations.settings'), 'count' => null],
    ];
@endphp

<nav class="tabs" aria-label="Location sections">
    @foreach ($locationTabs as $tab)
        <a class="tab {{ $tab['active'] ? 'is-active' : '' }}" href="{{ route($tab['route']) }}">
            {{ $tab['label'] }}
            @if ($tab['count'] !== null && (int) $tab['count'] > 0)
                <span class="tab-count">{{ number_format((int) $tab['count']) }}</span>
            @endif
        </a>
    @endforeach
</nav>
