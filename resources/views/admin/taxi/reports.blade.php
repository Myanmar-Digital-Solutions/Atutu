@extends('admin.layouts.app')

@section('title', 'Taxi reports')
@section('heading', 'Taxi')
@section('subheading', 'Demand, revenue and driver performance for the selected window')

@section('content')
    @include('admin.taxi.partials.tabs')

    <section class="panel">
        <div class="panel-body">
            <form class="filters" method="GET" action="{{ route('admin.taxi.reports') }}">
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Apply</button>
                <a class="btn btn-muted" href="{{ route('admin.taxi.reports') }}">Last 30 days</a>
                <span class="cell-sub">{{ $from->format('M j, Y') }} – {{ $to->format('M j, Y') }}</span>
            </form>
        </div>
    </section>

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Ride requests</span>
            <span class="stat-value">{{ number_format($stats['rides']) }}</span>
            <span class="stat-hint">Created in this window</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Completed</span>
            <span class="stat-value">{{ number_format($stats['completed']) }}</span>
            <span class="stat-hint">{{ $stats['completion_rate'] }}% completion rate</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Cancelled</span>
            <span class="stat-value">{{ number_format($stats['cancelled']) }}</span>
            <span class="stat-hint">Rider, driver or system</span>
        </div>
        <div class="stat">
            <span class="stat-label">Gross fares</span>
            <span class="stat-value">{{ number_format($stats['gross']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label(config('atutu.taxi.currency', 'MMK')) }} settled</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Commission</span>
            <span class="stat-value">{{ number_format($stats['commission']) }}</span>
            <span class="stat-hint">Platform revenue</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Average fare</span>
            <span class="stat-value">{{ number_format($stats['average_fare']) }}</span>
            <span class="stat-hint">Per completed trip · {{ number_format($stats['payouts']) }} paid to drivers</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Rides per day</h2>
        </div>
        <div class="panel-body">
            @include('admin.partials.chart', ['series' => $rideSeries, 'label' => 'Rides'])
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Gross fares per day</h2>
        </div>
        <div class="panel-body">
            @include('admin.partials.chart', ['series' => $grossSeries, 'label' => 'Gross fares'])
        </div>
    </section>

    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:16px;">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Top drivers</h2>
                <span class="cell-sub">By completed trips</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $driverItems])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Vehicle mix</h2>
                <span class="cell-sub">Completed trips by type</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $typeItems])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Status breakdown</h2>
                <span class="cell-sub">All requests in window</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $statusItems])
            </div>
        </section>
    </div>
@endsection
