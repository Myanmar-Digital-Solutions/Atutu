@extends('admin.layouts.app')

@section('title', 'Shop')
@section('heading', 'Shop')
@section('subheading', 'Catalogue health, orders, vendors and marketplace rules')

@section('content')
    @include('admin.shop.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-violet">
            <span class="stat-label">Products</span>
            <span class="stat-value">{{ number_format($stats['products']) }}</span>
            <span class="stat-hint">{{ number_format($stats['active_products']) }} active</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Open orders</span>
            <span class="stat-value">{{ number_format($stats['open_orders']) }}</span>
            <span class="stat-hint">{{ number_format($stats['orders']) }} orders all time</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Paid revenue</span>
            <span class="stat-value">{{ number_format($stats['revenue']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($currency) }} · {{ number_format($stats['today_revenue']) }} today</span>
        </div>
        <div class="stat">
            <span class="stat-label">Customers</span>
            <span class="stat-value">{{ number_format($stats['customers']) }}</span>
            <span class="stat-hint">Buyers with at least one order</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Vendors</span>
            <span class="stat-value">{{ number_format($stats['vendors']) }}</span>
            <span class="stat-hint">{{ number_format($stats['pending_vendors']) }} awaiting approval</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Low stock</span>
            <span class="stat-value">{{ number_format($stats['low_stock']) }}</span>
            <span class="stat-hint">5 units or fewer</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Out of stock</span>
            <span class="stat-value">{{ number_format($stats['out_of_stock']) }}</span>
            <span class="stat-hint">Hidden from checkout</span>
        </div>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Order value per day</h2>
                <span class="badge is-gray">{{ \App\Modules\Wallet\Support\Money::label($currency) }}</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.chart', ['series' => $series, 'label' => 'Order value ('.$currency.')'])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Top products by units sold</h2>
                <a class="btn btn-sm" href="{{ route('admin.shop.products.index') }}">All products</a>
            </div>
            @include('admin.partials.bar-list', ['items' => $topProducts])
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Recent orders</h2>
            <a class="btn btn-sm" href="{{ route('admin.shop.orders.index') }}">View all</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Order</th>
                        <th>Customer</th>
                        <th>Status</th>
                        <th>Payment</th>
                        <th class="num">Total</th>
                        <th>Placed</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($recentOrders as $order)
                        <tr>
                            <td>
                                <a class="cell-main" href="{{ route('admin.shop.orders.show', $order) }}">
                                    {{ $order->number }}
                                </a>
                            </td>
                            <td>
                                <div class="cell-main">{{ $order->user?->displayName() ?? 'Deleted member' }}</div>
                                <div class="cell-sub mono">{{ $order->user?->phone }}</div>
                            </td>
                            <td>
                                <span class="badge {{ match ($order->status) {
                                    'completed' => 'is-green',
                                    'shipped' => 'is-blue',
                                    'processing' => 'is-violet',
                                    'cancelled', 'refunded' => 'is-red',
                                    default => 'is-amber',
                                } }}">{{ ucfirst($order->status) }}</span>
                            </td>
                            <td>
                                <span class="badge {{ $order->payment_status === 'paid' ? 'is-green' : ($order->payment_status === 'refunded' ? 'is-red' : 'is-gray') }}">
                                    {{ ucfirst($order->payment_status) }}
                                </span>
                            </td>
                            <td class="num">
                                {{ number_format((int) $order->total) }}
                                <div class="cell-sub">{{ \App\Modules\Wallet\Support\Money::label($order->currency) }}</div>
                            </td>
                            <td class="cell-sub">{{ $order->created_at?->format('M j, Y H:i') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No orders yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Newest products</h2>
                <a class="btn btn-sm" href="{{ route('admin.shop.products.index', ['sort' => 'newest']) }}">All products</a>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Product</th>
                            <th>Vendor</th>
                            <th class="num">Price</th>
                            <th class="num">Stock</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($newProducts as $product)
                            <tr>
                                <td>
                                    <a class="cell-main" href="{{ route('admin.shop.products.show', $product) }}">{{ $product->name }}</a>
                                    <div class="cell-sub mono">{{ $product->sku }}</div>
                                </td>
                                <td class="cell-sub">{{ $product->vendor?->name ?? '—' }}</td>
                                <td class="num">{{ number_format((int) $product->price) }}</td>
                                <td class="num">{{ $product->isDigital() ? 'Digital' : number_format((int) $product->stock_quantity) }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4" class="empty">No products yet.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Vendors awaiting approval</h2>
                <a class="btn btn-sm" href="{{ route('admin.vendors.index', ['status' => 'pending']) }}">Review queue</a>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Vendor</th>
                            <th>Owner</th>
                            <th>Applied</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($pendingVendors as $vendor)
                            <tr>
                                <td>
                                    <a class="cell-main" href="{{ route('admin.vendors.show', $vendor) }}">{{ $vendor->name }}</a>
                                    <div class="cell-sub mono">{{ $vendor->slug }}</div>
                                </td>
                                <td>
                                    <div class="cell-main">{{ $vendor->user?->displayName() ?? 'Unknown' }}</div>
                                    <div class="cell-sub mono">{{ $vendor->user?->phone }}</div>
                                </td>
                                <td class="cell-sub">{{ $vendor->created_at?->format('M j, Y') }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="3" class="empty">No vendors waiting for review.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>
@endsection
