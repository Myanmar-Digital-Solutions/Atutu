@php
    $mpActiveCards = \App\Modules\Mingalarpar\Models\MingalarparCard::query()->current()->count();
    $mpMembers = \App\Modules\Mingalarpar\Models\MingalarparCard::query()->distinct()->count('user_id');
    $mpPendingMerchants = \App\Modules\Mingalarpar\Models\MarketMerchant::query()
        ->where('status', \App\Modules\Mingalarpar\Models\MarketMerchant::STATUS_PENDING)
        ->count();
    $mpPendingOffers = \App\Modules\Mingalarpar\Models\MarketOffer::query()
        ->where('status', \App\Modules\Mingalarpar\Models\MarketOffer::STATUS_PENDING)
        ->count();
    $mpActivePromotions = \App\Modules\MiniApps\Models\Promotion::query()
        ->whereIn('business_id', \App\Modules\Mingalarpar\Models\MarketMerchant::query()
            ->whereNotNull('business_id')
            ->select('business_id'))
        ->active()
        ->count();

    $mpTabs = [
        ['route' => 'admin.mingalarpar.index', 'label' => 'Overview', 'active' => request()->routeIs('admin.mingalarpar.index'), 'count' => null],
        ['route' => 'admin.mingalarpar.cards', 'label' => 'Cards', 'active' => request()->routeIs('admin.mingalarpar.cards'), 'count' => $mpActiveCards],
        ['route' => 'admin.mingalarpar.members', 'label' => 'Members', 'active' => request()->routeIs('admin.mingalarpar.members'), 'count' => $mpMembers],
        ['route' => 'admin.mingalarpar.categories', 'label' => 'Categories', 'active' => request()->routeIs('admin.mingalarpar.categories*'), 'count' => null],
        ['route' => 'admin.mingalarpar.merchants', 'label' => 'Merchants', 'active' => request()->routeIs('admin.mingalarpar.merchants*'), 'count' => $mpPendingMerchants],
        ['route' => 'admin.mingalarpar.offers', 'label' => 'Offers', 'active' => request()->routeIs('admin.mingalarpar.offers*'), 'count' => $mpPendingOffers],
        ['route' => 'admin.mingalarpar.discounts', 'label' => 'Discounts', 'active' => request()->routeIs('admin.mingalarpar.discounts'), 'count' => null],
        ['route' => 'admin.mingalarpar.promotions', 'label' => 'Promotions', 'active' => request()->routeIs('admin.mingalarpar.promotions*'), 'count' => $mpActivePromotions],
        ['route' => 'admin.mingalarpar.redemptions', 'label' => 'Redemptions', 'active' => request()->routeIs('admin.mingalarpar.redemptions*'), 'count' => null],
        ['route' => 'admin.mingalarpar.settings', 'label' => 'Settings', 'active' => request()->routeIs('admin.mingalarpar.settings*'), 'count' => null],
    ];
@endphp

<nav class="tabs" aria-label="Mingalarpar sections">
    @foreach ($mpTabs as $tab)
        <a class="tab {{ $tab['active'] ? 'is-active' : '' }}" href="{{ route($tab['route']) }}">
            {{ $tab['label'] }}
            @if ($tab['count'] !== null && (int) $tab['count'] > 0)
                <span class="tab-count">{{ number_format((int) $tab['count']) }}</span>
            @endif
        </a>
    @endforeach
</nav>
