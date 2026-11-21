@extends('admin.layouts.app')

@section('title', 'Trade escrow')
@section('heading', 'Trade')
@section('subheading', 'Escrow holds and settlement controls')

@section('content')
    @include('admin.trades.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-amber">
            <span class="stat-label">Held in escrow</span>
            <span class="stat-value">{{ number_format($stats['held']) }}</span>
            <span class="stat-hint">Open holds across all currencies</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Released</span>
            <span class="stat-value">{{ number_format($stats['released']) }}</span>
            <span class="stat-hint">Gross seller payouts</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Refunded</span>
            <span class="stat-value">{{ number_format($stats['refunded']) }}</span>
            <span class="stat-hint">Buyer refunds</span>
        </div>
        <div class="stat">
            <span class="stat-label">Frozen</span>
            <span class="stat-value">{{ number_format($stats['frozen']) }}</span>
            <span class="stat-hint">Held by open disputes</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.trades.escrow') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search order number or organization">
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="all" @selected($status === 'all')>All statuses</option>
                    @foreach (\App\Modules\Trade\Models\TradeEscrowHold::STATUSES as $option)
                        <option value="{{ $option }}" @selected($status === $option)>{{ ucfirst(str_replace('_', ' ', $option)) }}</option>
                    @endforeach
                </select>
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $status !== 'all')
                    <a class="btn btn-muted" href="{{ route('admin.trades.escrow') }}">Reset</a>
                @endif
            </form>
            <span class="badge is-gray">{{ number_format($holds->total()) }} holds</span>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Order</th>
                        <th>Buyer / Seller</th>
                        <th>Amount</th>
                        <th>Settled</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($holds as $hold)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $hold->order?->number ?? 'Order #'.$hold->order_id }}</div>
                                <div class="cell-sub">{{ ucfirst($hold->order?->status ?? 'unknown') }} · {{ \App\Modules\Wallet\Support\Money::label($hold->currency) }}</div>
                            </td>
                            <td class="cell-sub">
                                <div>{{ $hold->order?->buyerOrg?->name ?? 'Consumer' }}</div>
                                <div>{{ $hold->order?->sellerOrg?->name ?? '—' }}</div>
                            </td>
                            <td class="cell-main">{{ number_format((int) $hold->amount) }}</td>
                            <td class="cell-sub">
                                <div>Released: {{ number_format((int) $hold->released_amount) }}</div>
                                <div>Refunded: {{ number_format((int) $hold->refunded_amount) }}</div>
                                <div>Remaining: {{ number_format($hold->remaining()) }}</div>
                            </td>
                            <td>
                                @php($holdBadge = match ($hold->status) {
                                    'released' => 'is-green',
                                    'refunded' => 'is-red',
                                    'frozen' => 'is-amber',
                                    default => 'is-gray',
                                })
                                <span class="badge {{ $holdBadge }}">{{ ucfirst(str_replace('_', ' ', $hold->status)) }}</span>
                            </td>
                            <td>
                                @if ($hold->isOpen())
                                    <form method="POST" action="{{ route('admin.trades.escrow.release', $hold->order_id) }}"
                                          style="display:flex;gap:6px;align-items:center;margin-bottom:6px;">
                                        @csrf
                                        <input class="input" type="number" name="amount" min="1" placeholder="Amount (optional)" style="min-width:150px;">
                                        <button class="btn btn-sm btn-primary" type="submit">Release</button>
                                    </form>
                                    <form method="POST" action="{{ route('admin.trades.escrow.refund', $hold->order_id) }}"
                                          style="display:flex;gap:6px;align-items:center;">
                                        @csrf
                                        <input class="input" type="text" name="reason" maxlength="500" placeholder="Refund reason" style="min-width:150px;">
                                        <button class="btn btn-sm" type="submit">Refund</button>
                                    </form>
                                @else
                                    <span class="cell-sub">Settled</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No escrow holds match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $holds])
        </div>
    </section>
@endsection
