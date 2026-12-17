@php
    $miniAppsActiveCount = \App\Modules\MiniApps\Models\MiniApp::query()->where('is_active', true)->count();
    $miniAppsBusinessCount = \App\Modules\MiniApps\Models\Business::query()->where('is_active', true)->count();
    $miniAppsPromotionCount = \App\Modules\MiniApps\Models\Promotion::query()->active()->count();
    // The count an operator wants here is what members can actually download, not every
    // version that was ever packed.
    $miniAppsReleaseCount = \App\Modules\MiniApps\Models\MiniAppRelease::query()->published()->count();

    $miniAppsTabs = [
        ['route' => 'admin.miniapps.index', 'label' => 'Overview', 'active' => request()->routeIs('admin.miniapps.index'), 'count' => null],
        ['route' => 'admin.miniapps.apps', 'label' => 'Mini apps', 'active' => request()->routeIs('admin.miniapps.apps'), 'count' => $miniAppsActiveCount],
        ['route' => 'admin.miniapps.releases', 'label' => 'Releases', 'active' => request()->routeIs('admin.miniapps.releases'), 'count' => $miniAppsReleaseCount],
        ['route' => 'admin.miniapps.businesses', 'label' => 'Businesses', 'active' => request()->routeIs(['admin.miniapps.businesses', 'admin.miniapps.businesses.show']), 'count' => $miniAppsBusinessCount],
        ['route' => 'admin.miniapps.promotions', 'label' => 'Promotions', 'active' => request()->routeIs('admin.miniapps.promotions'), 'count' => $miniAppsPromotionCount],
        ['route' => 'admin.miniapps.areas', 'label' => 'Areas', 'active' => request()->routeIs('admin.miniapps.areas'), 'count' => null],
        ['route' => 'admin.miniapps.bus-routes', 'label' => 'Bus routes', 'active' => request()->routeIs('admin.miniapps.bus-routes'), 'count' => null],
        ['route' => 'admin.miniapps.settings', 'label' => 'Settings', 'active' => request()->routeIs('admin.miniapps.settings'), 'count' => null],
    ];
@endphp

<nav class="tabs" aria-label="Mini apps sections">
    @foreach ($miniAppsTabs as $tab)
        <a class="tab {{ $tab['active'] ? 'is-active' : '' }}" href="{{ route($tab['route']) }}" @if ($tab['active']) aria-current="page" @endif>
            {{ $tab['label'] }}
            @if ($tab['count'] !== null && (int) $tab['count'] > 0)
                <span class="tab-count">{{ number_format((int) $tab['count']) }}</span>
            @endif
        </a>
    @endforeach
</nav>
