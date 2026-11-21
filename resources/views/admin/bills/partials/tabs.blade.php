@php
    $billsTabs = [
        ['route' => 'admin.bills.index', 'label' => 'Overview', 'active' => request()->routeIs('admin.bills.index')],
        ['route' => 'admin.bills.providers', 'label' => 'Providers & products', 'active' => request()->routeIs('admin.bills.providers')],
        ['route' => 'admin.bills.payments', 'label' => 'Payments', 'active' => request()->routeIs('admin.bills.payments')],
    ];
@endphp

<nav class="tabs" aria-label="Mobile and bills sections">
    @foreach ($billsTabs as $tab)
        <a class="tab {{ $tab['active'] ? 'is-active' : '' }}" href="{{ route($tab['route']) }}">{{ $tab['label'] }}</a>
    @endforeach
</nav>
