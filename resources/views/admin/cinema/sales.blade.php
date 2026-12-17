@extends('admin.layouts.app')

@section('title', 'Cinema sales')
@section('heading', 'Cinema sales')
@section('subheading', 'Ticket orders, settlements and refunds')

@section('content')
    @include('admin.cinema.partials.tabs')

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Orders</h2>
            <span class="badge is-gray">{{ number_format($orders->total()) }} total</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Reference</th>
                        <th>Movie</th>
                        <th>Buyer</th>
                        <th>Seats</th>
                        <th class="num">Total</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($orders as $order)
                        <tr>
                            <td>
                                {{ $order->reference }}
                                <span class="cell-sub">{{ $order->created_at?->format('M j, Y H:i') }}</span>
                            </td>
                            <td>{{ $order->showtime?->movie?->title }}</td>
                            <td>{{ $order->buyer?->name }}</td>
                            <td>{{ $order->tickets->pluck('seat')->filter()->implode(', ') ?: 'GA' }}</td>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format((int) $order->total, $order->currency) }}</td>
                            <td>
                                <span class="badge {{ $order->status === 'paid' ? 'is-green' : 'is-red' }}">{{ $order->status }}</span>
                            </td>
                            <td>
                                @if ($order->status === \App\Modules\Cinema\Models\CinemaOrder::STATUS_PAID)
                                    <form method="POST" action="{{ route('admin.cinema.orders.refund', $order) }}">
                                        @csrf
                                        <button class="btn" type="submit">Refund</button>
                                    </form>
                                @else
                                    <span class="cell-sub">Refunded</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="empty">No orders yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @include('admin.partials.pagination', ['paginator' => $orders])
    </section>
@endsection
