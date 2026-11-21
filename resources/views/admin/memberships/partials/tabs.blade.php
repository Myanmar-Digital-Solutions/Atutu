@php
    $membershipPlanCount = \App\Modules\Memberships\Models\MembershipPlan::query()->count();
    $membershipMemberCount = \App\Modules\Memberships\Models\MembershipSubscription::query()->current()->count();
    $membershipRenewals = \App\Modules\Memberships\Models\MembershipSubscription::query()
        ->current()
        ->whereNotNull('ends_at')
        ->whereBetween('ends_at', [now(), now()->addDays(7)])
        ->count();

    $membershipTabs = [
        ['route' => 'admin.memberships.index', 'label' => 'Overview', 'active' => request()->routeIs('admin.memberships.index'), 'count' => null],
        ['route' => 'admin.memberships.plans', 'label' => 'Plans', 'active' => request()->routeIs([
            'admin.memberships.plans',
            'admin.memberships.show',
            'admin.memberships.create',
            'admin.memberships.edit',
        ]), 'count' => $membershipPlanCount],
        ['route' => 'admin.memberships.subscribers', 'label' => 'Subscribers', 'active' => request()->routeIs('admin.memberships.subscribers*'), 'count' => $membershipMemberCount],
        ['route' => 'admin.memberships.renewals', 'label' => 'Renewals', 'active' => request()->routeIs('admin.memberships.renewals*'), 'count' => $membershipRenewals],
        ['route' => 'admin.memberships.revenue', 'label' => 'Revenue', 'active' => request()->routeIs('admin.memberships.revenue*'), 'count' => null],
        ['route' => 'admin.memberships.reports', 'label' => 'Reports', 'active' => request()->routeIs('admin.memberships.reports*'), 'count' => null],
        ['route' => 'admin.memberships.settings', 'label' => 'Settings', 'active' => request()->routeIs('admin.memberships.settings'), 'count' => null],
    ];
@endphp

<nav class="tabs" aria-label="Membership sections">
    @foreach ($membershipTabs as $tab)
        <a class="tab {{ $tab['active'] ? 'is-active' : '' }}" href="{{ route($tab['route']) }}">
            {{ $tab['label'] }}
            @if ($tab['count'] !== null && (int) $tab['count'] > 0)
                <span class="tab-count">{{ number_format((int) $tab['count']) }}</span>
            @endif
        </a>
    @endforeach
</nav>
