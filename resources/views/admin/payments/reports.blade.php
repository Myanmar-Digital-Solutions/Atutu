@extends('admin.layouts.app')

@section('title', 'Payment reports')
@section('heading', 'Payments')
@section('subheading', 'Volume, refunds and gateway mix for the selected window')

@section('content')
    @include('admin.payments.partials.tabs')

    <section class="panel">
        <div class="panel-body">
            <form class="filters" method="GET" action="{{ route('admin.payments.reports') }}">
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Apply</button>
                <a class="btn btn-muted" href="{{ route('admin.payments.reports') }}">Last 30 days</a>
                <span class="cell-sub">{{ $from->format('M j, Y') }} – {{ $to->format('M j, Y') }}</span>
            </form>
        </div>
    </section>

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Payments</span>
            <span class="stat-value">{{ number_format($stats['payments']) }}</span>
            <span class="stat-hint">Created in this window</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Collected</span>
            <span class="stat-value">{{ number_format($stats['succeeded']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label(config('atutu.payments.currency', 'ATT')) }} succeeded</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Refunded</span>
            <span class="stat-value">{{ number_format($stats['refunds']) }}</span>
            <span class="stat-hint">Returned to customers</span>
        </div>
        <div class="stat">
            <span class="stat-label">Net collected</span>
            <span class="stat-value">{{ number_format($stats['net']) }}</span>
            <span class="stat-hint">Collected minus refunds</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Success rate</span>
            <span class="stat-value">{{ number_format($stats['success_rate'], 1) }}%</span>
            <span class="stat-hint">{{ number_format($stats['customers']) }} customers charged</span>
        </div>
        <div class="stat">
            <span class="stat-label">Average payment</span>
            <span class="stat-value">{{ number_format($stats['average']) }}</span>
            <span class="stat-hint">Per successful payment</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Payments per day</h2>
            <a class="btn btn-sm" href="{{ route('admin.payments.export', request()->query()) }}">Export CSV</a>
        </div>
        <div class="panel-body">
            @include('admin.partials.chart', ['series' => $series, 'label' => 'Payments'])
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Collected volume per day</h2>
            <span class="badge is-gray">{{ \App\Modules\Wallet\Support\Money::label(config('atutu.payments.currency', 'ATT')) }}</span>
        </div>
        <div class="panel-body">
            @include('admin.partials.chart', ['series' => $volumeSeries, 'label' => 'Collected volume'])
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Refunded volume per day</h2>
            <span class="badge is-gray">{{ \App\Modules\Wallet\Support\Money::label(config('atutu.payments.currency', 'ATT')) }}</span>
        </div>
        <div class="panel-body">
            @include('admin.partials.chart', ['series' => $refundSeries, 'label' => 'Refunded volume'])
        </div>
    </section>

    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:16px;">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Status breakdown</h2>
                <span class="cell-sub">All payments in window</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $statusItems])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Gateway mix</h2>
                <span class="cell-sub">Collected volume</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $gatewayItems])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Top customers</h2>
                <span class="cell-sub">By successful volume</span>
            </div>
            <div class="panel-body">
                @php
                    $customerItems = $topCustomers
                        ->map(fn ($row) => [
                            'label' => $row->user?->displayName() ?? 'Deleted member',
                            'value' => (int) $row->total,
                        ])
                        ->values();
                @endphp
                @include('admin.partials.bar-list', ['items' => $customerItems])
            </div>
        </section>
    </div>
@endsection
