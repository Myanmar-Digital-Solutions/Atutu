@extends('admin.layouts.app')

@section('title', 'Analytics')
@section('heading', 'Analytics')
@section('subheading')
    Growth, engagement, commerce and moderation over the last {{ $days }} days
@endsection

@section('content')
    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Reporting window</h2>
            <form class="filters" method="GET" action="{{ route('admin.analytics.index') }}">
                <select class="select" name="days" onchange="this.form.submit()">
                    @foreach ([7 => 'Last 7 days', 14 => 'Last 14 days', 30 => 'Last 30 days', 90 => 'Last 90 days'] as $value => $label)
                        <option value="{{ $value }}" @selected($days === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </form>
        </div>
    </section>

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">User base</span>
            <span class="stat-value">{{ number_format($overview['users']) }}</span>
            <span class="stat-hint">{{ number_format($overview['new_users']) }} new in window</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Daily active members</span>
            <span class="stat-value">{{ number_format($overview['dau']) }}</span>
            <span class="stat-hint">Active today</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">App installs</span>
            <span class="stat-value">{{ number_format($overview['installs']) }}</span>
            <span class="stat-hint">{{ number_format($overview['active_installs']) }} active · {{ number_format($overview['uninstalls']) }} uninstalled</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Revenue</span>
            <span class="stat-value">{{ number_format($overview['revenue']) }}</span>
            <span class="stat-hint">{{ number_format($overview['orders']) }} orders · {{ number_format($overview['payments']) }} payments</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Open reports</span>
            <span class="stat-value">{{ number_format($overview['open_reports']) }}</span>
            <span class="stat-hint">Awaiting moderation</span>
        </div>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Messages per day</h2>
                <span class="badge is-violet">{{ number_format($overview['messages']) }} total</span>
            </div>
            <div class="panel-body">
                @php($peak = max(1, (int) $series->max('messages')))
                <div class="chart">
                    @foreach ($series as $day)
                        <div class="chart-col">
                            <span class="chart-value">{{ number_format($day['messages']) }}</span>
                            <div class="chart-bar" style="height: {{ max(3, (int) round(($day['messages'] / $peak) * 100)) }}%"></div>
                            <span class="chart-label">{{ $day['label'] }}</span>
                        </div>
                    @endforeach
                </div>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Revenue per day</h2>
                <span class="badge is-green">{{ \App\Modules\Wallet\Support\Money::format($overview['revenue'], config('atutu.shop.currency', 'MMK')) }}</span>
            </div>
            <div class="panel-body">
                @php($revenuePeak = max(1, (int) $series->max('revenue')))
                <div class="chart">
                    @foreach ($series as $day)
                        <div class="chart-col">
                            <span class="chart-value">{{ number_format($day['revenue']) }}</span>
                            <div class="chart-bar" style="height: {{ max(3, (int) round(($day['revenue'] / $revenuePeak) * 100)) }}%; background: linear-gradient(180deg, #10b981, #a7f3d0);"></div>
                            <span class="chart-label">{{ $day['label'] }}</span>
                        </div>
                    @endforeach
                </div>
            </div>
        </section>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">New installs and members</h2>
            </div>
            <div class="panel-body flush">
                @foreach ($series as $day)
                    <div class="list-row">
                        <div class="list-main">
                            <div class="cell-main">{{ $day['label'] }}</div>
                            <div class="cell-sub">{{ number_format($day['installs']) }} installs · {{ number_format($day['users']) }} new members</div>
                        </div>
                        <span class="badge is-gray">{{ number_format($day['orders']) }} orders</span>
                    </div>
                @endforeach
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Top products</h2>
                <a class="panel-link" href="{{ route('admin.shop.products.index') }}">Catalog</a>
            </div>
            <div class="panel-body flush">
                @forelse ($topProducts as $product)
                    <div class="list-row">
                        <div class="list-main">
                            <div class="cell-main">{{ $product['name'] }}</div>
                            <div class="cell-sub">{{ number_format($product['quantity']) }} sold</div>
                        </div>
                        <span class="cell-main">{{ number_format($product['revenue']) }}</span>
                    </div>
                @empty
                    <div class="empty">No paid orders yet.</div>
                @endforelse
            </div>
        </section>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Orders by status</h2>
                <a class="panel-link" href="{{ route('admin.shop.orders.index') }}">Orders</a>
            </div>
            <div class="panel-body flush">
                @forelse ($orderStatuses as $status => $total)
                    <div class="list-row">
                        <div class="list-main"><div class="cell-main">{{ ucfirst($status) }}</div></div>
                        <span class="badge is-gray">{{ number_format($total) }}</span>
                    </div>
                @empty
                    <div class="empty">No orders yet.</div>
                @endforelse
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Payments by status</h2>
                <a class="panel-link" href="{{ route('admin.payments.index') }}">Payments</a>
            </div>
            <div class="panel-body flush">
                @forelse ($paymentStatuses as $status => $total)
                    <div class="list-row">
                        <div class="list-main"><div class="cell-main">{{ ucfirst($status) }}</div></div>
                        <span class="badge is-gray">{{ number_format($total) }}</span>
                    </div>
                @empty
                    <div class="empty">No payments yet.</div>
                @endforelse
            </div>
        </section>
    </div>
@endsection
