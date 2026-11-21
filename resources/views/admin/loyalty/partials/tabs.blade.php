@php
    $loyaltyAccountCount = \App\Modules\Memberships\Models\LoyaltyAccount::query()->count();
    $loyaltyRedemptionCount = \App\Modules\Memberships\Models\LoyaltyTransaction::query()
        ->where('reason', \App\Modules\Memberships\Models\LoyaltyTransaction::REASON_REDEEMED)
        ->where('created_at', '>=', now()->subDays(30))
        ->count();

    $loyaltyTabs = [
        ['route' => 'admin.loyalty.index', 'label' => 'Overview', 'active' => request()->routeIs('admin.loyalty.index'), 'count' => null],
        ['route' => 'admin.loyalty.accounts', 'label' => 'Accounts', 'active' => request()->routeIs([
            'admin.loyalty.accounts',
            'admin.loyalty.show',
        ]), 'count' => $loyaltyAccountCount],
        ['route' => 'admin.loyalty.transactions', 'label' => 'Transactions', 'active' => request()->routeIs([
            'admin.loyalty.transactions',
            'admin.loyalty.transactions.export',
        ]), 'count' => null],
        ['route' => 'admin.loyalty.redemptions', 'label' => 'Redemptions', 'active' => request()->routeIs([
            'admin.loyalty.redemptions',
            'admin.loyalty.redemptions.export',
        ]), 'count' => $loyaltyRedemptionCount],
        ['route' => 'admin.loyalty.tiers', 'label' => 'Tiers', 'active' => request()->routeIs('admin.loyalty.tiers'), 'count' => null],
        ['route' => 'admin.loyalty.reports', 'label' => 'Reports', 'active' => request()->routeIs([
            'admin.loyalty.reports',
            'admin.loyalty.reports.export',
        ]), 'count' => null],
        ['route' => 'admin.loyalty.settings', 'label' => 'Settings', 'active' => request()->routeIs('admin.loyalty.settings'), 'count' => null],
    ];
@endphp

<nav class="tabs" aria-label="Loyalty sections">
    @foreach ($loyaltyTabs as $tab)
        <a class="tab {{ $tab['active'] ? 'is-active' : '' }}" href="{{ route($tab['route']) }}">
            {{ $tab['label'] }}
            @if ($tab['count'] !== null && (int) $tab['count'] > 0)
                <span class="tab-count">{{ number_format((int) $tab['count']) }}</span>
            @endif
        </a>
    @endforeach
</nav>
