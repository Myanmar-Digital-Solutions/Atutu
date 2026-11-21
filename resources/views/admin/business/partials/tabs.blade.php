@php
    $businessExpiring = \App\Modules\BusinessAccounts\Models\BusinessSubscription::query()
        ->where('status', \App\Modules\BusinessAccounts\Models\BusinessSubscription::STATUS_ACTIVE)
        ->whereBetween('ends_at', [now(), now()->copy()->addDays(7)])
        ->count();
    $businessScheduledBroadcasts = \App\Modules\BusinessAccounts\Models\BusinessBroadcast::query()
        ->where('status', \App\Modules\BusinessAccounts\Models\BusinessBroadcast::STATUS_SCHEDULED)
        ->count();

    $businessTabs = [
        ['route' => 'admin.business.index', 'label' => 'Overview', 'active' => request()->routeIs('admin.business.index'), 'count' => null],
        ['route' => 'admin.business.plans.index', 'label' => 'Plans', 'active' => request()->routeIs('admin.business.plans.*'), 'count' => null],
        ['route' => 'admin.business.addons.index', 'label' => 'Add-ons', 'active' => request()->routeIs('admin.business.addons.*'), 'count' => null],
        ['route' => 'admin.business.purchases.index', 'label' => 'Purchases', 'active' => request()->routeIs('admin.business.purchases.*'), 'count' => null],
        ['route' => 'admin.business.subscribers.index', 'label' => 'Subscribers', 'active' => request()->routeIs('admin.business.subscribers.*'), 'count' => $businessExpiring],
        ['route' => 'admin.business.broadcasts.index', 'label' => 'Broadcasts', 'active' => request()->routeIs('admin.business.broadcasts.*'), 'count' => $businessScheduledBroadcasts],
        ['route' => 'admin.business.settings', 'label' => 'Settings', 'active' => request()->routeIs('admin.business.settings'), 'count' => null],
    ];
@endphp

<nav class="tabs" aria-label="Business account sections">
    @foreach ($businessTabs as $tab)
        <a class="tab {{ $tab['active'] ? 'is-active' : '' }}" href="{{ route($tab['route']) }}">
            {{ $tab['label'] }}
            @if ($tab['count'] !== null && (int) $tab['count'] > 0)
                <span class="tab-count">{{ number_format((int) $tab['count']) }}</span>
            @endif
        </a>
    @endforeach
</nav>
