@extends('admin.layouts.app')

@section('title', 'Stays & events')
@section('heading', 'Stays & events')
@section('subheading', 'Property bookings, room inventory and event ticketing')

@section('content')
    @php($currency = config('atutu.bookings.currency', 'MMK'))

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">Stay revenue</span>
            <span class="stat-value">{{ number_format($stats['revenue']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($currency) }} booked, net of refunds {{ number_format($stats['refunded']) }}</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Stay bookings</span>
            <span class="stat-value">{{ number_format($stats['bookings']) }}</span>
            <span class="stat-hint">{{ number_format($stats['upcoming']) }} upcoming check-ins</span>
        </div>
        <div class="stat">
            <span class="stat-label">Properties</span>
            <span class="stat-value">{{ number_format($stats['properties']) }}</span>
            <span class="stat-hint">{{ number_format($stats['published_properties']) }} published</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Events</span>
            <span class="stat-value">{{ number_format($stats['events']) }}</span>
            <span class="stat-hint">{{ number_format($stats['published_events']) }} published</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Tickets sold</span>
            <span class="stat-value">{{ number_format($stats['tickets_sold']) }}</span>
            <span class="stat-hint">{{ number_format($stats['ticket_orders']) }} paid orders</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Ticket revenue</span>
            <span class="stat-value">{{ number_format($stats['ticket_revenue']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($currency) }} across paid orders</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Stay bookings per day</h2>
            <div style="display:flex;gap:8px;">
                <a class="btn btn-sm" href="{{ route('admin.stays.properties.index') }}">Properties</a>
                <a class="btn btn-sm btn-muted" href="{{ route('admin.stays.bookings.index') }}">Bookings</a>
                <a class="btn btn-sm btn-muted" href="{{ route('admin.events.index') }}">Events</a>
                <a class="btn btn-sm btn-muted" href="{{ route('admin.events.orders.index') }}">Ticket orders</a>
            </div>
        </div>
        <div class="panel-body">
            @include('admin.partials.chart', ['series' => $series, 'label' => 'Stay bookings'])
        </div>
    </section>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Recent stays</h2>
                <a class="btn btn-sm" href="{{ route('admin.stays.bookings.index') }}">View all</a>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Reference</th>
                            <th>Guest</th>
                            <th>Property</th>
                            <th>Check-in</th>
                            <th class="num">Total</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($recentStays as $stay)
                            <tr>
                                <td>
                                    <a class="link" href="{{ route('admin.stays.bookings.show', $stay) }}">{{ $stay->reference }}</a>
                                    <span class="cell-sub">{{ $stay->created_at?->diffForHumans() }}</span>
                                </td>
                                <td>{{ $stay->guest_name }}</td>
                                <td>{{ $stay->property?->name ?? '—' }}</td>
                                <td>{{ $stay->check_in?->format('M j, Y') }}</td>
                                <td class="num">{{ \App\Modules\Wallet\Support\Money::format((int) $stay->total, $stay->currency) }}</td>
                                <td><span class="badge {{ $stay->status === 'cancelled' ? 'is-red' : 'is-green' }}">{{ str_replace('_', ' ', $stay->status) }}</span></td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="empty">No stays yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Upcoming events</h2>
                <a class="btn btn-sm" href="{{ route('admin.events.index') }}">View all</a>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Event</th>
                            <th>Venue</th>
                            <th>Starts</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($upcomingEvents as $event)
                            <tr>
                                <td><a class="link" href="{{ route('admin.events.show', $event) }}">{{ $event->title }}</a></td>
                                <td>{{ $event->venue_name }}, {{ $event->city }}</td>
                                <td>{{ $event->starts_at?->format('M j, Y H:i') }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="3" class="empty">No upcoming events.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>
@endsection
