@extends('admin.layouts.app')

@section('title', 'Trade reports')
@section('heading', 'Trade')
@section('subheading', 'Listing supply, buyer demand and seller performance for the selected window')

@section('content')
    @include('admin.trades.partials.tabs')

    <section class="panel">
        <div class="panel-body">
            <form class="filters" method="GET" action="{{ route('admin.trades.reports') }}">
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Apply</button>
                <a class="btn btn-muted" href="{{ route('admin.trades.reports') }}">Last 30 days</a>
                <span class="cell-sub">{{ $from->format('M j, Y') }} – {{ $to->format('M j, Y') }}</span>
            </form>
        </div>
    </section>

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Listings created</span>
            <span class="stat-value">{{ number_format($stats['listings']) }}</span>
            <span class="stat-hint">{{ number_format($stats['sellers']) }} sellers posted</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Offers</span>
            <span class="stat-value">{{ number_format($stats['offers']) }}</span>
            <span class="stat-hint">Selling listings</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Wants</span>
            <span class="stat-value">{{ number_format($stats['wants']) }}</span>
            <span class="stat-hint">Buyer requests</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Inquiries</span>
            <span class="stat-value">{{ number_format($stats['inquiries']) }}</span>
            <span class="stat-hint">{{ number_format($stats['inquiry_rate']) }} per 100 listings</span>
        </div>
        <div class="stat">
            <span class="stat-label">Average price</span>
            <span class="stat-value">{{ number_format($stats['average_price']) }}</span>
            <span class="stat-hint">Priced listings only</span>
        </div>
        <div class="stat is-gray">
            <span class="stat-label">Views</span>
            <span class="stat-value">{{ number_format($stats['views']) }}</span>
            <span class="stat-hint">{{ number_format($stats['active']) }} still active</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Listings per day</h2>
        </div>
        <div class="panel-body">
            @include('admin.partials.chart', ['series' => $listingSeries, 'label' => 'Trade listings'])
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Inquiries per day</h2>
        </div>
        <div class="panel-body">
            @include('admin.partials.chart', ['series' => $inquirySeries, 'label' => 'Trade inquiries'])
        </div>
    </section>

    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:16px;">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Category mix</h2>
                <span class="cell-sub">Listings created in window</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $categoryItems])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Trade types</h2>
                <span class="cell-sub">B2B, B2C and marketplace</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $typeItems])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Top sellers</h2>
                <span class="cell-sub">By inquiries received</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $sellerItems])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Top locations</h2>
                <span class="cell-sub">Where listings come from</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $locationItems])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Status breakdown</h2>
                <span class="cell-sub">Listings created in window</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $statusItems])
            </div>
        </section>
    </div>
@endsection
