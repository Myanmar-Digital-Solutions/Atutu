@php
    $priceTabs = [
        ['route' => 'admin.prices.index', 'label' => 'Overview', 'active' => request()->routeIs('admin.prices.index')],
        ['route' => 'admin.prices.items', 'label' => 'Items', 'active' => request()->routeIs('admin.prices.items')],
        ['route' => 'admin.prices.quotes', 'label' => 'Price reports', 'active' => request()->routeIs('admin.prices.quotes')],
        ['route' => 'admin.prices.alerts', 'label' => 'Alerts', 'active' => request()->routeIs('admin.prices.alerts')],
        ['route' => 'admin.market-prices.settings', 'label' => 'Settings', 'active' => request()->routeIs('admin.market-prices.settings')],
    ];
@endphp

<nav class="tabs" aria-label="Market prices sections">
    @foreach ($priceTabs as $tab)
        <a class="tab {{ $tab['active'] ? 'is-active' : '' }}" href="{{ route($tab['route']) }}">{{ $tab['label'] }}</a>
    @endforeach
</nav>
