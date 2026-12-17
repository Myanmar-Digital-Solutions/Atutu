@php
    $territoryPendingCount = \App\Modules\Territory\Models\TerritoryAgent::query()->where('status', 'pending')->count();
    $territoryActiveCount = \App\Modules\Territory\Models\TerritoryAgent::query()->live()->count();
    $territoryDivisionCount = \App\Modules\Territory\Models\GeoDivision::query()->count();
    $territoryFenceCount = \App\Modules\Territory\Models\TerritoryBoundary::query()->active()->count();
    $territoryRequestCount = \App\Modules\Territory\Models\TerritoryChangeRequest::query()->pending()->count();

    $territoryTabs = [
        ['route' => 'admin.territory.divisions', 'label' => 'Territories', 'active' => request()->routeIs('admin.territory.divisions'), 'count' => $territoryDivisionCount],
        ['route' => 'admin.territory.boundaries', 'label' => 'Fences', 'active' => request()->routeIs('admin.territory.boundaries'), 'count' => $territoryFenceCount],
        ['route' => 'admin.territory.agents', 'label' => 'Representatives', 'active' => request()->routeIs('admin.territory.agents'), 'count' => $territoryActiveCount],
        ['route' => 'admin.territory.applications', 'label' => 'Applications', 'active' => request()->routeIs('admin.territory.applications'), 'count' => $territoryPendingCount],
        ['route' => 'admin.territory.requests', 'label' => 'Change requests', 'active' => request()->routeIs('admin.territory.requests'), 'count' => $territoryRequestCount],
    ];
@endphp

<nav class="tabs" aria-label="Territory sections">
    @foreach ($territoryTabs as $tab)
        <a class="tab {{ $tab['active'] ? 'is-active' : '' }}" href="{{ route($tab['route']) }}" @if ($tab['active']) aria-current="page" @endif>
            {{ $tab['label'] }}
            @if ($tab['count'] !== null && (int) $tab['count'] > 0)
                <span class="tab-count">{{ number_format((int) $tab['count']) }}</span>
            @endif
        </a>
    @endforeach
</nav>
