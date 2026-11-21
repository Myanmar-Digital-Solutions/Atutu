@extends('admin.layouts.app')

@section('title', $stay->reference)
@section('heading', 'Stays')
@section('subheading', $stay->reference.' · '.($stay->property?->name ?? 'Property'))

@section('content')
    @include('admin.bookings.partials.tabs')

    <div class="panel-head" style="margin-bottom:12px;">
        <a class="btn btn-sm btn-muted" href="{{ route('admin.stays.bookings.index') }}">Back to bookings</a>
        <div style="display:flex;gap:8px;">
            @if ($stay->status === \App\Modules\Bookings\Models\BookingStay::STATUS_CONFIRMED)
                <form method="POST" action="{{ route('admin.stays.bookings.check-in', $stay) }}">
                    @csrf
                    <button class="btn btn-sm" type="submit">Check in</button>
                </form>
                <form method="POST" action="{{ route('admin.stays.bookings.check-out', $stay) }}">
                    @csrf
                    <button class="btn btn-sm btn-primary" type="submit">Check out & settle</button>
                </form>
            @endif
            @if ($stay->status !== \App\Modules\Bookings\Models\BookingStay::STATUS_CANCELLED)
                <form method="POST" action="{{ route('admin.stays.bookings.cancel', $stay) }}" onsubmit="return confirm('Cancel this stay and refund the guest?');">
                    @csrf
                    <input type="hidden" name="reason" value="Cancelled by admin">
                    <button class="btn btn-sm btn-muted" type="submit">Cancel & refund</button>
                </form>
            @endif
        </div>
    </div>

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">Total paid</span>
            <span class="stat-value">{{ number_format((int) $stay->total) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($stay->currency) }} · refunded {{ number_format((int) $stay->refund_amount) }}</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Status</span>
            <span class="stat-value" style="font-size:20px;">{{ str_replace('_', ' ', $stay->status) }}</span>
            <span class="stat-hint">Payment {{ $stay->payment_status }}</span>
        </div>
        <div class="stat">
            <span class="stat-label">Check-in</span>
            <span class="stat-value" style="font-size:20px;">{{ $stay->check_in?->format('M j, Y') }}</span>
            <span class="stat-hint">from {{ $stay->property?->check_in_time ?? '14:00' }}</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Check-out</span>
            <span class="stat-value" style="font-size:20px;">{{ $stay->check_out?->format('M j, Y') }}</span>
            <span class="stat-hint">{{ (int) $stay->nights }} nights · {{ (int) $stay->rooms }} room(s)</span>
        </div>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head"><h2 class="panel-title">Booking</h2></div>
            <div class="table-wrap">
                <table class="table">
                    <tbody>
                        <tr><th>Property</th><td>{{ $stay->property?->name ?? '—' }}</td></tr>
                        <tr><th>Room type</th><td>{{ $stay->roomType?->name ?? '—' }}</td></tr>
                        <tr><th>Guest</th><td>{{ $stay->guest_name }}</td></tr>
                        <tr><th>Phone</th><td>{{ $stay->guest_phone ?? '—' }}</td></tr>
                        <tr><th>Email</th><td>{{ $stay->guest_email ?? '—' }}</td></tr>
                        <tr><th>Guests</th><td>{{ (int) $stay->guests }}</td></tr>
                        <tr><th>Special requests</th><td>{{ $stay->special_requests ?? '—' }}</td></tr>
                        <tr><th>Booked by</th><td>{{ $stay->guest?->displayName() ?? '—' }}</td></tr>
                        <tr><th>Provider</th><td>{{ $stay->provider?->displayName() ?? 'Platform-operated' }}</td></tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head"><h2 class="panel-title">Pricing & policy</h2></div>
            <div class="table-wrap">
                <table class="table">
                    <tbody>
                        <tr><th>Nightly rate</th><td class="num">{{ number_format((int) $stay->nightly_rate) }}</td></tr>
                        <tr><th>Subtotal</th><td class="num">{{ number_format((int) $stay->subtotal) }}</td></tr>
                        <tr><th>Taxes</th><td class="num">{{ number_format((int) $stay->taxes) }}</td></tr>
                        <tr><th>Service fee</th><td class="num">{{ number_format((int) $stay->service_fee) }}</td></tr>
                        <tr><th>Total</th><td class="num"><strong>{{ \App\Modules\Wallet\Support\Money::format((int) $stay->total, $stay->currency) }}</strong></td></tr>
                        <tr><th>Refunded</th><td class="num">{{ number_format((int) $stay->refund_amount) }}</td></tr>
                        <tr><th>Cancellation</th><td>{{ str_replace('_', ' ', $stay->cancellation_policy) }} · {{ (int) $stay->cancellation_free_hours }}h · {{ (int) $stay->cancellation_refund_bps / 100 }}%</td></tr>
                        <tr><th>Cancel reason</th><td>{{ $stay->cancel_reason ?? '—' }}</td></tr>
                        <tr><th>Settled</th><td>{{ $stay->settled_at?->format('M j, Y H:i') ?? 'Not settled' }}</td></tr>
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    @if ($stay->review)
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Guest review</h2>
                <span class="badge is-green">{{ (int) $stay->review->rating }} / 5</span>
            </div>
            <div class="panel-body">
                <p>{{ $stay->review->comment ?? 'No comment.' }}</p>
                <p class="cell-sub">
                    Cleanliness {{ (int) $stay->review->cleanliness }} · Location {{ (int) $stay->review->location }} ·
                    Service {{ (int) $stay->review->service }} · Value {{ (int) $stay->review->value }}
                </p>
            </div>
        </section>
    @endif
@endsection
