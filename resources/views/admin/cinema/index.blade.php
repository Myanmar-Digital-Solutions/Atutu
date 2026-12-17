@extends('admin.layouts.app')

@section('title', 'Cinema')
@section('heading', 'Cinema & movie tickets')
@section('subheading', 'Venues, movies, seat maps, showtimes, check-in and sales')

@section('content')
    @include('admin.cinema.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Movies</span>
            <span class="stat-value">{{ number_format($stats['movies']) }}</span>
            <span class="stat-hint">{{ number_format($stats['published']) }} published</span>
        </div>
        <div class="stat">
            <span class="stat-label">Venues</span>
            <span class="stat-value">{{ number_format($stats['venues']) }}</span>
            <span class="stat-hint">Cinemas</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Upcoming showtimes</span>
            <span class="stat-value">{{ number_format($stats['upcoming']) }}</span>
            <span class="stat-hint">{{ number_format($stats['cancelled']) }} cancelled</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Tickets sold</span>
            <span class="stat-value">{{ number_format($stats['tickets']) }}</span>
            <span class="stat-hint">{{ number_format($stats['today_tickets']) }} issued today</span>
        </div>
        <div class="stat">
            <span class="stat-label">Revenue</span>
            <span class="stat-value">{{ number_format($stats['revenue']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label(config('atutu.cinema.currency', 'MMK')) }} paid</span>
        </div>
        <div class="stat">
            <span class="stat-label">Open queues</span>
            <span class="stat-value">{{ number_format($stats['waitlist']) }}</span>
            <span class="stat-hint">{{ number_format($stats['watchlist']) }} watchlist · {{ number_format($stats['unsettled']) }} unsettled</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Needs attention</h2>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Signal</th>
                        <th class="num">Count</th>
                        <th>Where to work</th>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <td>
                            <strong>Paid orders not settled</strong>
                            <span class="cell-sub">Collected money still waiting for the venue payout</span>
                        </td>
                        <td class="num">{{ number_format($stats['unsettled']) }}</td>
                        <td>
                            <a class="btn" href="{{ route('admin.cinema.sales') }}">Sales</a>
                        </td>
                    </tr>
                    <tr>
                        <td>
                            <strong>Open waitlist entries</strong>
                            <span class="cell-sub">Members waiting for seats on sold-out screens</span>
                        </td>
                        <td class="num">{{ number_format($stats['waitlist']) }}</td>
                        <td>
                            <a class="btn" href="{{ route('admin.cinema.tickets') }}">Tickets</a>
                        </td>
                    </tr>
                    <tr>
                        <td>
                            <strong>Cancelled showtimes</strong>
                            <span class="cell-sub">Screen closures that refunded every paid order</span>
                        </td>
                        <td class="num">{{ number_format($stats['cancelled']) }}</td>
                        <td>
                            <a class="btn" href="{{ route('admin.cinema.showtimes', ['showtime_status' => 'cancelled']) }}">Showtimes</a>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Latest orders</h2>
            <a class="btn" href="{{ route('admin.cinema.sales') }}">All sales</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Reference</th>
                        <th>Movie</th>
                        <th>Buyer</th>
                        <th class="num">Total</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($recentOrders as $order)
                        <tr>
                            <td>{{ $order->reference }}</td>
                            <td>{{ $order->showtime?->movie?->title }}</td>
                            <td>{{ $order->buyer?->name }}</td>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format((int) $order->total, $order->currency) }}</td>
                            <td>
                                <span class="badge {{ $order->status === 'paid' ? 'is-green' : 'is-red' }}">{{ $order->status }}</span>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="empty">No orders yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Latest tickets</h2>
            <a class="btn" href="{{ route('admin.cinema.tickets') }}">All tickets</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Code</th>
                        <th>Movie</th>
                        <th>Venue</th>
                        <th>Seat</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($recentTickets as $ticket)
                        <tr>
                            <td>{{ $ticket->code }}</td>
                            <td>{{ $ticket->showtime?->movie?->title }}</td>
                            <td>{{ $ticket->showtime?->venue?->name }}</td>
                            <td>{{ $ticket->seat ?: 'GA' }}</td>
                            <td><span class="badge {{ $ticket->status === 'valid' ? 'is-green' : ($ticket->status === 'used' ? 'is-blue' : 'is-red') }}">{{ $ticket->status }}</span></td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="empty">No tickets yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
