@php
    $harvestQueueCount = \App\Modules\Harvest\Models\HarvestItem::query()
        ->where('status', \App\Modules\Harvest\Models\HarvestItem::STATUS_PENDING)
        ->count();

    $harvestSourceCount = \App\Modules\Harvest\Models\HarvestSource::query()->count();

    $harvestNavTabs = [
        ['route' => 'admin.harvest.index', 'label' => 'Approval queue', 'active' => ['admin.harvest.index', 'admin.harvest.show'], 'count' => $harvestQueueCount],
        ['route' => 'admin.harvest.sources', 'label' => 'Sources', 'active' => ['admin.harvest.sources', 'admin.harvest.sources.*'], 'count' => $harvestSourceCount],
    ];

    if (Route::has('admin.harvest.settings')) {
        $harvestNavTabs[] = ['route' => 'admin.harvest.settings', 'label' => 'Settings', 'active' => ['admin.harvest.settings'], 'count' => null];
    }
@endphp

<nav class="tabs" aria-label="Harvest sections">
    @foreach ($harvestNavTabs as $tab)
        <a class="tab {{ request()->routeIs($tab['active']) ? 'is-active' : '' }}" href="{{ route($tab['route']) }}">
            {{ $tab['label'] }}
            @if ($tab['count'] !== null && (int) $tab['count'] > 0)
                <span class="tab-count">{{ number_format((int) $tab['count']) }}</span>
            @endif
        </a>
    @endforeach
</nav>
