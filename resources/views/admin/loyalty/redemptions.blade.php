@extends('admin.layouts.app')

@section('title', 'Loyalty redemptions')
@section('heading', 'Loyalty')
@section('subheading', 'Points spent at checkout and the value returned to members')

@section('content')
    @include('admin.loyalty.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-violet">
            <span class="stat-label">Redeemed points</span>
            <span class="stat-value">{{ number_format($stats['points']) }}</span>
            <span class="stat-hint">Across {{ number_format($stats['entries']) }} redemptions</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Value returned</span>
            <span class="stat-value">{{ number_format($stats['value']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label(config('atutu.wallet.currency', 'ATT')) }} at the point rate</span>
        </div>
        <div class="stat">
            <span class="stat-label">Members redeeming</span>
            <span class="stat-value">{{ number_format($stats['members']) }}</span>
            <span class="stat-hint">Distinct customers</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Orders discounted</span>
            <span class="stat-value">{{ number_format($stats['orders']) }}</span>
            <span class="stat-hint">Linked shop orders</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Average redemption</span>
            <span class="stat-value">{{ number_format($stats['avg']) }}</span>
            <span class="stat-hint">Points per redemption</span>
        </div>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Top redeemers</h2>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $topRedeemers])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">How redemptions settle</h2>
            </div>
            <div class="panel-body">
                <p class="cell-sub" style="margin:0 0 10px;">Point redemptions are recorded when a customer pays part of an order with loyalty points. Cancelled orders return the points through a refunded ledger entry.</p>
                <a class="btn btn-sm" href="{{ route('admin.loyalty.transactions', ['reason' => 'refunded']) }}">View refunded points</a>
            </div>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.loyalty.redemptions') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search customer, order or note">
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route('admin.loyalty.redemptions') }}">Reset</a>
                @endif
            </form>
            <a class="btn" href="{{ route('admin.loyalty.redemptions.export', request()->query()) }}">Export CSV</a>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Entry</th>
                        <th>Customer</th>
                        <th class="num">Points</th>
                        <th>Order</th>
                        <th>Note</th>
                        <th>Date</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($redemptions as $redemption)
                        <tr>
                            <td class="mono">#{{ $redemption->id }}</td>
                            <td>
                                @if ($redemption->user)
                                    <a class="cell-main" href="{{ route('admin.loyalty.show', $redemption->user_id) }}">{{ $redemption->user->displayName() }}</a>
                                @else
                                    <div class="cell-main">Deleted member</div>
                                @endif
                                <div class="cell-sub mono">#{{ $redemption->user_id }}</div>
                            </td>
                            <td class="num">
                                <span class="badge is-red">−{{ number_format(abs($redemption->points)) }}</span>
                            </td>
                            <td class="cell-sub">
                                @if ($redemption->order)
                                    <a href="{{ route('admin.shop.orders.show', $redemption->order) }}">{{ $redemption->order->number }}</a>
                                @else
                                    —
                                @endif
                            </td>
                            <td class="cell-sub">{{ $redemption->note ?: '—' }}</td>
                            <td class="cell-sub">{{ $redemption->created_at?->format('M j, Y H:i') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No redemptions match these filters.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $redemptions])
        </div>
    </section>
@endsection
