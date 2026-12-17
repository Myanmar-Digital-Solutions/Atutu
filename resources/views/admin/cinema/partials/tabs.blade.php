@php
    $cinemaTabMovies = \App\Modules\Cinema\Models\CinemaMovie::query()->count();
    $cinemaTabVenues = \App\Modules\Cinema\Models\CinemaVenue::query()->count();
    $cinemaTabShowtimes = \App\Modules\Cinema\Models\CinemaShowtime::query()
        ->upcoming()
        ->where('status', \App\Modules\Cinema\Models\CinemaShowtime::STATUS_SCHEDULED)
        ->count();
    $cinemaTabOrders = \App\Modules\Cinema\Models\CinemaOrder::query()->paid()->count();
    $cinemaTabTickets = \App\Modules\Cinema\Models\CinemaTicket::query()
        ->whereIn('status', [
            \App\Modules\Cinema\Models\CinemaTicket::STATUS_VALID,
            \App\Modules\Cinema\Models\CinemaTicket::STATUS_USED,
        ])
        ->count();

    $cinemaTabs = [
        ['route' => 'admin.cinema.index', 'label' => 'Overview', 'active' => request()->routeIs('admin.cinema.index'), 'count' => null],
        ['route' => 'admin.cinema.venues', 'label' => 'Venues', 'active' => request()->routeIs('admin.cinema.venues'), 'count' => $cinemaTabVenues],
        ['route' => 'admin.cinema.movies', 'label' => 'Movies', 'active' => request()->routeIs('admin.cinema.movies'), 'count' => $cinemaTabMovies],
        ['route' => 'admin.cinema.showtimes', 'label' => 'Showtimes', 'active' => request()->routeIs('admin.cinema.showtimes'), 'count' => $cinemaTabShowtimes],
        ['route' => 'admin.cinema.sales', 'label' => 'Sales', 'active' => request()->routeIs('admin.cinema.sales'), 'count' => $cinemaTabOrders],
        ['route' => 'admin.cinema.tickets', 'label' => 'Tickets', 'active' => request()->routeIs('admin.cinema.tickets'), 'count' => $cinemaTabTickets],
    ];
@endphp

<nav class="tabs" aria-label="Cinema sections">
    @foreach ($cinemaTabs as $tab)
        <a class="tab {{ $tab['active'] ? 'is-active' : '' }}" href="{{ route($tab['route']) }}">
            {{ $tab['label'] }}
            @if ($tab['count'] !== null && (int) $tab['count'] > 0)
                <span class="tab-count">{{ number_format((int) $tab['count']) }}</span>
            @endif
        </a>
    @endforeach
</nav>
