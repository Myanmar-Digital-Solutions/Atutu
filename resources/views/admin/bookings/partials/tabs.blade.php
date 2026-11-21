@php
    $bookingTabs = [
        ['route' => 'admin.stays.index', 'label' => 'Overview', 'pattern' => 'admin.stays.index'],
        ['route' => 'admin.stays.properties.index', 'label' => 'Properties', 'pattern' => ['admin.stays.properties.*']],
        ['route' => 'admin.stays.bookings.index', 'label' => 'Stay bookings', 'pattern' => ['admin.stays.bookings.*']],
        ['route' => 'admin.events.index', 'label' => 'Events', 'pattern' => ['admin.events.index', 'admin.events.show', 'admin.events.ticket-types.*', 'admin.events.check-in', 'admin.events.settle']],
        ['route' => 'admin.events.orders.index', 'label' => 'Ticket orders', 'pattern' => ['admin.events.orders.*']],
    ];
@endphp

<nav class="tabs" aria-label="Bookings sections">
    @foreach ($bookingTabs as $tab)
        <a class="tab {{ request()->routeIs($tab['pattern']) ? 'is-active' : '' }}" href="{{ route($tab['route']) }}">
            {{ $tab['label'] }}
        </a>
    @endforeach
</nav>
