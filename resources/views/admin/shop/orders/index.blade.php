@extends('admin.layouts.app')

@section('title', 'Shop orders')
@section('heading', 'Shop')
@section('subheading', 'Order fulfilment, payment state and cancellations')

@section('content')
    @include('admin.shop.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">Paid revenue</span>
            <span class="stat-value">{{ number_format($stats['paid']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label(config('atutu.shop.currency', 'MMK')) }} across all time</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Open orders</span>
            <span class="stat-value">{{ number_format($stats['open']) }}</span>
            <span class="stat-hint">Pending, processing or shipped</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Placed today</span>
            <span class="stat-value">{{ number_format($stats['today']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::format($stats['today_total'], config('atutu.shop.currency', 'MMK')) }}</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Average order</span>
            <span class="stat-value">{{ number_format($stats['avg']) }}</span>
            <span class="stat-hint">Per order value</span>
        </div>
        <div class="stat">
            <span class="stat-label">Discounts</span>
            <span class="stat-value">{{ number_format($stats['discounts']) }}</span>
            <span class="stat-hint">{{ number_format($stats['points']) }} from loyalty points</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Cancelled</span>
            <span class="stat-value">{{ number_format($stats['cancelled']) }}</span>
            <span class="stat-hint">{{ number_format($stats['refunded']) }} refunded payments</span>
        </div>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Orders placed</h2>
                <a class="btn btn-sm" href="{{ route('admin.shop.orders.export', request()->query()) }}">Export CSV</a>
            </div>
            <div class="panel-body">
                @include('admin.partials.chart', ['series' => $series, 'label' => 'Orders'])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Revenue trend</h2>
                <span class="badge is-gray">{{ \App\Modules\Wallet\Support\Money::label(config('atutu.shop.currency', 'MMK')) }}</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.chart', ['series' => $revenueSeries, 'label' => 'Revenue'])
            </div>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.shop.orders.index') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search number or customer">
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="all" @selected($status === 'all')>All statuses</option>
                    @foreach (\App\Modules\Shop\Models\Order::STATUSES as $option)
                        <option value="{{ $option }}" @selected($status === $option)>{{ ucfirst($option) }}</option>
                    @endforeach
                </select>
                <select class="select" name="payment_status" onchange="this.form.submit()">
                    <option value="all" @selected($paymentStatus === 'all')>All payments</option>
                    <option value="unpaid" @selected($paymentStatus === 'unpaid')>Unpaid</option>
                    <option value="paid" @selected($paymentStatus === 'paid')>Paid</option>
                    <option value="refunded" @selected($paymentStatus === 'refunded')>Refunded</option>
                </select>
                <select class="select" name="vendor" onchange="this.form.submit()">
                    <option value="0">All sellers</option>
                    @foreach ($vendors as $seller)
                        <option value="{{ $seller->id }}" @selected($vendorFilter === $seller->id)>{{ $seller->name }}</option>
                    @endforeach
                </select>
                <select class="select" name="sort" onchange="this.form.submit()">
                    <option value="newest" @selected($sort === 'newest')>Newest first</option>
                    <option value="oldest" @selected($sort === 'oldest')>Oldest first</option>
                    <option value="total" @selected($sort === 'total')>Highest total</option>
                </select>
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $status !== 'all' || $paymentStatus !== 'all' || $vendorFilter > 0 || request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route('admin.shop.orders.index') }}">Reset</a>
                @endif
            </form>
            <span class="badge is-gray">{{ number_format($orders->total()) }} orders</span>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Order</th>
                        <th>Customer</th>
                        <th class="num">Items</th>
                        <th class="num">Total</th>
                        <th>Status</th>
                        <th>Payment</th>
                        <th>Placed</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($orders as $order)
                        <tr>
                            <td>
                                <div class="cell-main"><a href="{{ route('admin.shop.orders.show', $order) }}">{{ $order->number }}</a></div>
                                <div class="cell-sub">#{{ $order->id }}</div>
                            </td>
                            <td>
                                <div class="cell-main"><a href="{{ route('admin.users.show', $order->user_id) }}">{{ $order->user?->displayName() ?? 'Deleted member' }}</a></div>
                                <div class="cell-sub mono">{{ $order->user?->phone }}</div>
                            </td>
                            <td class="num">{{ number_format($order->items_count) }}</td>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format($order->total, $order->currency) }}</td>
                            <td><span class="badge is-gray">{{ ucfirst($order->status) }}</span></td>
                            <td>
                                <span class="badge {{ $order->payment_status === 'paid' ? 'is-green' : ($order->payment_status === 'refunded' ? 'is-violet' : 'is-amber') }}">
                                    {{ ucfirst($order->payment_status) }}
                                </span>
                            </td>
                            <td class="cell-sub">{{ $order->placed_at?->format('M j, Y H:i') ?? $order->created_at?->format('M j, Y H:i') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No orders match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $orders])
        </div>
    </section>
@endsection
