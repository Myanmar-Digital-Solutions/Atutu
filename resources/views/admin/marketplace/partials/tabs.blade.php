@php
    $marketplaceVisibleCount = \App\Modules\Marketplace\Models\MarketplaceListing::query()->visible()->count();
    $marketplacePendingOffers = \App\Modules\Marketplace\Models\MarketplaceOffer::query()
        ->where('status', \App\Modules\Marketplace\Models\MarketplaceOffer::STATUS_PENDING)
        ->count();

    $marketplaceTabs = [
        ['route' => 'admin.marketplace.index', 'label' => 'Overview', 'active' => request()->routeIs('admin.marketplace.index'), 'count' => null],
        ['route' => 'admin.marketplace.listings', 'label' => 'Listings', 'active' => request()->routeIs(['admin.marketplace.listings', 'admin.marketplace.listings.show']), 'count' => $marketplaceVisibleCount],
        ['route' => 'admin.marketplace.offers', 'label' => 'Offers', 'active' => request()->routeIs('admin.marketplace.offers'), 'count' => $marketplacePendingOffers],
        ['route' => 'admin.marketplace.sellers', 'label' => 'Sellers', 'active' => request()->routeIs('admin.marketplace.sellers'), 'count' => null],
        ['route' => 'admin.marketplace.settings', 'label' => 'Settings', 'active' => request()->routeIs('admin.marketplace.settings'), 'count' => null],
    ];
@endphp

<nav class="tabs" aria-label="Marketplace sections">
    @foreach ($marketplaceTabs as $tab)
        <a class="tab {{ $tab['active'] ? 'is-active' : '' }}" href="{{ route($tab['route']) }}">
            {{ $tab['label'] }}
            @if ($tab['count'] !== null && (int) $tab['count'] > 0)
                <span class="tab-count">{{ number_format((int) $tab['count']) }}</span>
            @endif
        </a>
    @endforeach
</nav>
