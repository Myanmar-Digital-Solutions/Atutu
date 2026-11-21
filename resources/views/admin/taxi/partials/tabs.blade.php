@php
    $taxiPendingDrivers = \App\Modules\Taxi\Models\TaxiDriver::query()
        ->where('status', \App\Modules\Taxi\Models\TaxiDriver::STATUS_PENDING)
        ->count();
    $taxiLiveRides = \App\Modules\Taxi\Models\TaxiRide::query()->active()->count();

    $taxiTabs = [
        ['route' => 'admin.taxi.index', 'label' => 'Overview', 'active' => request()->routeIs('admin.taxi.index'), 'count' => null],
        ['route' => 'admin.taxi.drivers.index', 'label' => 'Drivers', 'active' => request()->routeIs('admin.taxi.drivers.*'), 'count' => $taxiPendingDrivers],
        ['route' => 'admin.taxi.riders.index', 'label' => 'Riders', 'active' => request()->routeIs('admin.taxi.riders.*'), 'count' => null],
        ['route' => 'admin.taxi.live', 'label' => 'Live', 'active' => request()->routeIs('admin.taxi.live'), 'count' => $taxiLiveRides],
        ['route' => 'admin.taxi.rides.index', 'label' => 'History', 'active' => request()->routeIs('admin.taxi.rides.*'), 'count' => null],
        ['route' => 'admin.taxi.vehicle-types', 'label' => 'Fare settings', 'active' => request()->routeIs([
            'admin.taxi.vehicle-types*',
            'admin.taxi.pricing-rules*',
            'admin.taxi.fare-calculator',
        ]), 'count' => null],
        ['route' => 'admin.taxi.fixed-routes', 'label' => 'Fixed routes', 'active' => request()->routeIs('admin.taxi.fixed-routes*'), 'count' => null],
        ['route' => 'admin.taxi.invoices.index', 'label' => 'Invoices', 'active' => request()->routeIs('admin.taxi.invoices.*'), 'count' => null],
        ['route' => 'admin.taxi.reports', 'label' => 'Reports', 'active' => request()->routeIs('admin.taxi.reports'), 'count' => null],
        ['route' => 'admin.taxi.settings', 'label' => 'Settings', 'active' => request()->routeIs('admin.taxi.settings'), 'count' => null],
    ];
@endphp

<nav class="tabs" aria-label="Taxi sections">
    @foreach ($taxiTabs as $tab)
        <a class="tab {{ $tab['active'] ? 'is-active' : '' }}" href="{{ route($tab['route']) }}">
            {{ $tab['label'] }}
            @if ($tab['count'] !== null && (int) $tab['count'] > 0)
                <span class="tab-count">{{ number_format((int) $tab['count']) }}</span>
            @endif
        </a>
    @endforeach
</nav>
