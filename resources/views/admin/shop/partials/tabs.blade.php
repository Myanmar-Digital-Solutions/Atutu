@php
    $shopPendingVendors = \App\Modules\Shop\Models\Vendor::query()
        ->where('status', \App\Modules\Shop\Models\Vendor::STATUS_PENDING)
        ->count();
    $shopOpenOrders = \App\Modules\Shop\Models\Order::query()
        ->whereIn('status', [
            \App\Modules\Shop\Models\Order::STATUS_PENDING,
            \App\Modules\Shop\Models\Order::STATUS_PROCESSING,
            \App\Modules\Shop\Models\Order::STATUS_SHIPPED,
        ])
        ->count();
    $shopActiveCoupons = \App\Modules\Shop\Models\Coupon::query()->active()->count();
    $shopActiveDiscounts = \App\Modules\Shop\Models\Discount::query()->active()->count();
    $shopPendingContributors = \App\Modules\Shop\Models\Product::query()
        ->whereNotNull('contributor_id')
        ->whereNull('vendor_id')
        ->where('submission_status', \App\Modules\Shop\Models\Product::SUBMISSION_PENDING)
        ->whereNotNull('submitted_at')
        ->count();

    $shopTabs = [
        ['route' => 'admin.shop.index', 'label' => 'Overview', 'active' => request()->routeIs('admin.shop.index'), 'count' => null],
        ['route' => 'admin.shop.products.index', 'label' => 'Catalog', 'active' => request()->routeIs('admin.shop.products.*'), 'count' => null],
        ['route' => 'admin.shop.music.index', 'label' => 'Music', 'active' => request()->routeIs('admin.shop.music.*'), 'count' => null],
        ['route' => 'admin.shop.ebooks.index', 'label' => 'eBooks', 'active' => request()->routeIs('admin.shop.ebooks.*'), 'count' => null],
        ['route' => 'admin.shop.contributors.index', 'label' => 'Contributions', 'active' => request()->routeIs('admin.shop.contributors.*'), 'count' => $shopPendingContributors],
        ['route' => 'admin.shop.publishers.index', 'label' => 'Publishers', 'active' => request()->routeIs('admin.shop.publishers.*'), 'count' => null],
        ['route' => 'admin.vendors.index', 'label' => 'Vendors', 'active' => request()->routeIs('admin.vendors.*'), 'count' => $shopPendingVendors],
        ['route' => 'admin.shop.orders.index', 'label' => 'Orders', 'active' => request()->routeIs('admin.shop.orders.*'), 'count' => $shopOpenOrders],
        ['route' => 'admin.coupons.index', 'label' => 'Coupons', 'active' => request()->routeIs('admin.coupons.*'), 'count' => $shopActiveCoupons],
        ['route' => 'admin.discounts.index', 'label' => 'Discounts', 'active' => request()->routeIs('admin.discounts.*'), 'count' => $shopActiveDiscounts],
        ['route' => 'admin.shop.settings', 'label' => 'Settings', 'active' => request()->routeIs('admin.shop.settings'), 'count' => null],
    ];
@endphp

<nav class="tabs" aria-label="Shop sections">
    @foreach ($shopTabs as $tab)
        <a class="tab {{ $tab['active'] ? 'is-active' : '' }}" href="{{ route($tab['route']) }}">
            {{ $tab['label'] }}
            @if ($tab['count'] !== null && (int) $tab['count'] > 0)
                <span class="tab-count">{{ number_format((int) $tab['count']) }}</span>
            @endif
        </a>
    @endforeach
</nav>
