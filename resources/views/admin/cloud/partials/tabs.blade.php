@php
    $cloudPlanCount = \App\Modules\Cloud\Models\CloudPlan::query()->count();
    $cloudPaying = \App\Modules\Cloud\Models\CloudSubscription::query()->current()->count('id');
    $cloudExpiring = \App\Modules\Cloud\Models\CloudSubscription::query()->current()
        ->whereNotNull('ends_at')
        ->whereBetween('ends_at', [now(), now()->addDays(7)])
        ->count();
    $cloudOver = \App\Modules\Cloud\Models\CloudUsage::query()->whereNotNull('over_since')->count();

    $cloudTabs = [
        ['route' => 'admin.cloud.index', 'label' => 'Overview', 'active' => request()->routeIs('admin.cloud.index'), 'count' => null],
        ['route' => 'admin.cloud.plans', 'label' => 'Storage packs', 'active' => request()->routeIs('admin.cloud.plans*'), 'count' => $cloudPlanCount],
        ['route' => 'admin.cloud.members', 'label' => 'Members', 'active' => request()->routeIs('admin.cloud.members*'), 'count' => null],
        ['route' => 'admin.cloud.windows', 'label' => 'Purchases', 'active' => request()->routeIs('admin.cloud.windows*'), 'count' => $cloudPaying],
        ['route' => 'admin.cloud.revenue', 'label' => 'Revenue', 'active' => request()->routeIs('admin.cloud.revenue*'), 'count' => null],
        ['route' => 'admin.cloud.settings', 'label' => 'Settings', 'active' => request()->routeIs('admin.cloud.settings'), 'count' => null],
    ];
@endphp

<nav class="tabs" aria-label="Cloud storage sections">
    @foreach ($cloudTabs as $tab)
        <a class="tab {{ $tab['active'] ? 'is-active' : '' }}" href="{{ route($tab['route']) }}">
            {{ $tab['label'] }}
            @if ($tab['count'] !== null && (int) $tab['count'] > 0)
                <span class="tab-count">{{ number_format((int) $tab['count']) }}</span>
            @endif
        </a>
    @endforeach

    @if ($cloudOver > 0)
        <span class="badge is-red tiny" title="Members holding more than their allowance">{{ number_format($cloudOver) }} over quota</span>
    @endif
</nav>
