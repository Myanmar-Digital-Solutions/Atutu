@extends('admin.layouts.app')

@section('title', 'Ticket orders')
@section('heading', 'Events')
@section('subheading', 'Ticket purchases, refunds and check-ins')

@section('content')
    @include('admin.bookings.partials.tabs')

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.events.orders.index') }}">
                <input class="input" type="search" name="q" value="{{ request('q') }}" placeholder="Reference or buyer name">
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="">All statuses</option>
                    @foreach (\App\Modules\Bookings\Models\BookingTicketOrder::STATUSES as $status)
                        <option value="{{ $status }}" @selected(request('status') === $status)>{{ ucfirst($status) }}</option>
                    @endforeach
                </select>
                <select class="select" name="event_id" onchange="this.form.submit()">
                    <option value="">All events</option>
                    @foreach ($events as $event)
                        <option value="{{ $event->id }}" @selected((int) request('event_id') === (int) $event->id)>{{ $event->title }}</option>
                    @endforeach
                </select>
                <select class="select" name="sort" onchange="this.form.submit()">
                    <option value="newest" @selected(request('sort', 'newest') === 'newest')>Newest</option>
                    <option value="total" @selected(request('sort') === 'total')>Highest value</option>
                </select>
                <input class="input" type="date" name="from" value="{{ request('from') }}">
                <input class="input" type="date" name="to" value="{{ request('to') }}">
                <button class="btn" type="submit">Filter</button>
            </form>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Reference</th>
                        <th>Buyer</th>
                        <th>Event</th>
                        <th class="num">Tickets</th>
                        <th class="num">Total</th>
                        <th>Payment</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($orders as $order)
                        <tr>
                            <td>
                                <a class="link" href="{{ route('admin.events.orders.show', $order) }}">{{ $order->reference }}</a>
                                <span class="cell-sub">{{ $order->created_at?->format('M j, Y H:i') }}</span>
                            </td>
                            <td>
                                {{ $order->user?->displayName() ?? '—' }}
                                <span class="cell-sub">{{ $order->user?->email ?? '' }}</span>
                            </td>
                            <td>
                                {{ $order->event?->title ?? '—' }}
                                <span class="cell-sub">{{ $order->event?->starts_at?->format('M j, Y H:i') }}</span>
                            </td>
                            <td class="num">{{ (int) $order->tickets->count() }}</td>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format((int) $order->total, $order->currency) }}</td>
                            <td><span class="badge {{ $order->payment_status === 'refunded' ? 'is-amber' : 'is-green' }}">{{ $order->payment_status }}</span></td>
                            <td>
                                <span class="badge {{ $order->status === 'refunded' ? 'is-amber' : ($order->status === 'cancelled' ? 'is-red' : 'is-green') }}">
                                    {{ $order->status }}
                                </span>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="empty">No ticket orders match the filters.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
