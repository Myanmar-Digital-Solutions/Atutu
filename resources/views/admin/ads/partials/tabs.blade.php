@php
    $adsPending = \App\Modules\Ads\Models\AdCampaign::query()
        ->where('status', \App\Modules\Ads\Models\AdCampaign::STATUS_PENDING)
        ->count();
    $adsActive = \App\Modules\Ads\Models\AdCampaign::query()
        ->where('status', \App\Modules\Ads\Models\AdCampaign::STATUS_ACTIVE)
        ->count();

    $adsTabs = [
        ['route' => 'admin.ads.index', 'label' => 'Overview', 'active' => request()->routeIs('admin.ads.index'), 'count' => null],
        ['route' => 'admin.ads.campaigns', 'label' => 'Campaigns', 'active' => request()->routeIs([
            'admin.ads.campaigns',
            'admin.ads.show',
        ]), 'count' => $adsActive],
        ['route' => 'admin.ads.pending', 'label' => 'Review queue', 'active' => request()->routeIs('admin.ads.pending'), 'count' => $adsPending],
        ['route' => 'admin.ads.advertisers', 'label' => 'Advertisers', 'active' => request()->routeIs('admin.ads.advertisers'), 'count' => null],
        ['route' => 'admin.ads.placements', 'label' => 'Placements', 'active' => request()->routeIs('admin.ads.placements'), 'count' => null],
        ['route' => 'admin.ads.viewers', 'label' => 'Viewers', 'active' => request()->routeIs('admin.ads.viewers'), 'count' => null],
        ['route' => 'admin.ads.reports', 'label' => 'Reports', 'active' => request()->routeIs('admin.ads.reports'), 'count' => null],
        ['route' => 'admin.ads.settings', 'label' => 'Settings', 'active' => request()->routeIs('admin.ads.settings'), 'count' => null],
    ];
@endphp

<nav class="tabs" aria-label="Advertise sections">
    @foreach ($adsTabs as $tab)
        <a class="tab {{ $tab['active'] ? 'is-active' : '' }}" href="{{ route($tab['route']) }}">
            {{ $tab['label'] }}
            @if ($tab['count'] !== null && (int) $tab['count'] > 0)
                <span class="tab-count">{{ number_format((int) $tab['count']) }}</span>
            @endif
        </a>
    @endforeach
</nav>
