@extends('admin.layouts.app')

@section('title', $order->reference)
@section('heading', 'Events')
@section('subheading', $order->reference.' · '.($order->event?->title ?? 'Event'))

@section('content')
    @include('admin.bookings.partials.tabs')

    <div class="panel-head" style="margin-bottom:12px;">
        <a class="btn btn-sm btn-muted" href="{{ route('admin.events.orders.index') }}">Back to ticket orders</a>
        <div style="display:flex;gap:8px;">
            @if ($order->event)
                <a class="btn btn-sm btn-muted" href="{{ route('admin.events.show', $order->event) }}">View event</a>
            @endif
            @if ($order->status !== \App\Modules\Bookings\Models\BookingTicketOrder::STATUS_REFUNDED)
                <form method="POST" action="{{ route('admin.events.orders.refund', $order) }}" onsubmit="return confirm('Refund this ticket order in full?');">
                    @csrf
                    <input type="hidden" name="reason" value="Refunded by admin">
                    <button class="btn btn-sm btn-primary" type="submit">Refund in full</button>
                </form>
            @endif
        </div>
    </div>

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">Total paid</span>
            <span class="stat-value">{{ number_format((int) $order->total) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($order->currency) }} · refunded {{ number_format((int) $order->refund_amount) }}</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Status</span>
            <span class="stat-value" style="font-size:20px;">{{ $order->status }}</span>
            <span class="stat-hint">Payment {{ $order->payment_status }}</span>
        </div>
        <div class="stat">
            <span class="stat-label">Tickets</span>
            <span class="stat-value">{{ (int) $order->tickets->count() }}</span>
            <span class="stat-hint">{{ (int) $order->tickets->where('status', 'used')->count() }} checked in</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Settled</span>
            <span class="stat-value" style="font-size:20px;">{{ $order->settled_at?->format('M j, Y') ?? 'Pending' }}</span>
            <span class="stat-hint">{{ $order->settled_at?->format('H:i') }}</span>
        </div>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head"><h2 class="panel-title">Order</h2></div>
            <div class="table-wrap">
                <table class="table">
                    <tbody>
                        <tr><th>Reference</th><td>{{ $order->reference }}</td></tr>
                        <tr><th>Event</th><td>{{ $order->event?->title ?? '—' }}</td></tr>
                        <tr><th>Venue</th><td>{{ $order->event ? $order->event->venue_name.', '.$order->event->city : '—' }}</td></tr>
                        <tr><th>Buyer</th><td>{{ $order->user?->displayName() ?? '—' }}</td></tr>
                        <tr><th>Email</th><td>{{ $order->user?->email ?? '—' }}</td></tr>
                        <tr><th>Purchased</th><td>{{ $order->created_at?->format('M j, Y H:i') }}</td></tr>
                        <tr><th>Cancelled</th><td>{{ $order->cancelled_at?->format('M j, Y H:i') ?? '—' }}</td></tr>
                        <tr><th>Cancelled by</th><td>{{ $order->cancelledBy?->displayName() ?? '—' }}</td></tr>
                        <tr><th>Cancel reason</th><td>{{ $order->cancel_reason ?? '—' }}</td></tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head"><h2 class="panel-title">Pricing</h2></div>
            <div class="table-wrap">
                <table class="table">
                    <tbody>
                        <tr><th>Subtotal</th><td class="num">{{ number_format((int) $order->subtotal) }}</td></tr>
                        <tr><th>Service fee</th><td class="num">{{ number_format((int) $order->service_fee) }}</td></tr>
                        <tr><th>Total</th><td class="num"><strong>{{ \App\Modules\Wallet\Support\Money::format((int) $order->total, $order->currency) }}</strong></td></tr>
                        <tr><th>Refunded</th><td class="num">{{ number_format((int) $order->refund_amount) }}</td></tr>
                        <tr><th>Settled</th><td>{{ $order->settled_at?->format('M j, Y H:i') ?? 'Not settled' }}</td></tr>
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Tickets</h2>
            <span class="badge is-gray">{{ (int) $order->tickets->count() }} issued</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Code</th>
                        <th>Type</th>
                        <th>Attendee</th>
                        <th>Seat</th>
                        <th>Checked in</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($order->tickets as $ticket)
                        <tr>
                            <td><span class="cell-sub">{{ $ticket->code }}</span></td>
                            <td>{{ $ticket->ticketType?->name ?? '—' }}</td>
                            <td>
                                {{ $ticket->attendee_name ?? '—' }}
                                <span class="cell-sub">{{ $ticket->attendee_email }}</span>
                            </td>
                            <td>{{ $ticket->seat ?? '—' }}</td>
                            <td>{{ $ticket->checked_in_at?->format('M j, H:i') ?? '—' }}</td>
                            <td>
                                <span class="badge {{ $ticket->status === 'valid' ? 'is-green' : ($ticket->status === 'used' ? 'is-blue' : 'is-amber') }}">
                                    {{ $ticket->status }}
                                </span>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="empty">No tickets issued on this order.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
