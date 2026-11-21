@extends('admin.layouts.app')

@section('title', 'Trade analytics')
@section('heading', 'Trade')
@section('subheading', 'Windowed funnel, revenue and supplier performance for RFQs, quotes and orders')

@section('content')
    @include('admin.trades.partials.tabs')

    @php
        $formatValue = function (array $map): string {
            if ($map === []) {
                return '—';
            }

            return collect($map)->map(fn ($value, $currency) => \App\Modules\Wallet\Support\Money::format((int) $value, $currency))->implode(' · ');
        };

        $totals = $data['totals'];
        $conversion = $data['conversion'];
    @endphp

    <section class="panel">
        <div class="panel-body">
            <form class="filters" method="GET" action="{{ route('admin.trades.analytics') }}">
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Apply</button>
                <a class="btn btn-muted" href="{{ route('admin.trades.analytics') }}">Last 30 days</a>
                <a class="btn btn-muted" href="{{ route('admin.trades.analytics.export', ['from' => $from->toDateString(), 'to' => $to->toDateString()]) }}">Export orders CSV</a>
                <span class="cell-sub">{{ $from->format('M j, Y') }} – {{ $to->format('M j, Y') }}</span>
            </form>
        </div>
    </section>

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">RFQs created</span>
            <span class="stat-value">{{ number_format($totals['rfqs']) }}</span>
            <span class="stat-hint">{{ number_format($conversion['rfq_to_quote'], 1) }}% received a quote</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Quotes sent</span>
            <span class="stat-value">{{ number_format($totals['quotes']) }}</span>
            <span class="stat-hint">{{ number_format($totals['quotes_accepted']) }} accepted</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Orders</span>
            <span class="stat-value">{{ number_format($totals['orders']) }}</span>
            <span class="stat-hint">{{ number_format($totals['completed_orders']) }} completed</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">GMV</span>
            <span class="stat-value">{{ $formatValue($totals['gmv']) }}</span>
            <span class="stat-hint">{{ number_format($conversion['order_completion'], 1) }}% completion</span>
        </div>
        <div class="stat">
            <span class="stat-label">Commission</span>
            <span class="stat-value">{{ $formatValue($totals['commission']) }}</span>
            <span class="stat-hint">Snapshotted on each order</span>
        </div>
        <div class="stat is-gray">
            <span class="stat-label">Active counterparties</span>
            <span class="stat-value">{{ number_format($totals['buyers'] + $totals['sellers']) }}</span>
            <span class="stat-hint">{{ number_format($totals['buyers']) }} buyers · {{ number_format($totals['sellers']) }} sellers</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Orders per day</h2>
            <span class="cell-sub">{{ number_format($conversion['quote_to_order'], 1) }}% of quotes became orders</span>
        </div>
        <div class="panel-body">
            @include('admin.partials.chart', ['series' => $orderSeries, 'label' => 'Trade orders'])
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Quotes per day</h2>
        </div>
        <div class="panel-body">
            @include('admin.partials.chart', ['series' => $quoteSeries, 'label' => 'Trade quotes'])
        </div>
    </section>

    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:16px;">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Top sellers</h2>
                <span class="cell-sub">By orders in window</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $sellerItems])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Order modes</h2>
                <span class="cell-sub">B2B, B2C, G2B and G2G</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $modeItems])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Top categories</h2>
                <span class="cell-sub">RFQs plus quotes</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $categoryItems])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Funnel conversion</h2>
            </div>
            <div class="panel-body">
                <div class="bar-list">
                    <div class="bar-row">
                        <span class="bar-label">RFQ → quote</span>
                        <div class="bar-track">
                            <div class="bar-fill" style="width: {{ max(2, min(100, (int) round($conversion['rfq_to_quote']))) }}%"></div>
                        </div>
                        <span class="bar-value">{{ number_format($conversion['rfq_to_quote'], 1) }}%</span>
                    </div>
                    <div class="bar-row">
                        <span class="bar-label">Quote → order</span>
                        <div class="bar-track">
                            <div class="bar-fill" style="width: {{ max(2, min(100, (int) round($conversion['quote_to_order']))) }}%"></div>
                        </div>
                        <span class="bar-value">{{ number_format($conversion['quote_to_order'], 1) }}%</span>
                    </div>
                    <div class="bar-row">
                        <span class="bar-label">Order → completed</span>
                        <div class="bar-track">
                            <div class="bar-fill" style="width: {{ max(2, min(100, (int) round($conversion['order_completion']))) }}%"></div>
                        </div>
                        <span class="bar-value">{{ number_format($conversion['order_completion'], 1) }}%</span>
                    </div>
                </div>
            </div>
        </section>
    </div>
@endsection
