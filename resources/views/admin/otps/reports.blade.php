@extends('admin.layouts.app')

@section('title', 'OTP reports')
@section('heading', 'OTP logs')
@section('subheading', 'Request volume, verification outcomes and retry behaviour for the selected window')

@section('content')
    @include('admin.otps.partials.tabs')

    <section class="panel">
        <div class="panel-body">
            <form class="filters" method="GET" action="{{ route('admin.otps.reports') }}">
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Apply</button>
                <a class="btn btn-muted" href="{{ route('admin.otps.reports') }}">Last 30 days</a>
                <span class="cell-sub">{{ $from->format('M j, Y') }} – {{ $to->format('M j, Y') }}</span>
            </form>
        </div>
    </section>

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Codes requested</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">{{ number_format($stats['distinct_phones']) }} distinct phones</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Verified</span>
            <span class="stat-value">{{ number_format($stats['consumed']) }}</span>
            <span class="stat-hint">{{ $stats['success_rate'] }}% success rate</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Active</span>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <span class="stat-hint">Unused and not expired</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Expired unused</span>
            <span class="stat-value">{{ number_format($stats['expired']) }}</span>
            <span class="stat-hint">Never consumed</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">High attempts</span>
            <span class="stat-value">{{ number_format($stats['high_attempts']) }}</span>
            <span class="stat-hint">3 or more attempts</span>
        </div>
        <div class="stat">
            <span class="stat-label">Max attempts</span>
            <span class="stat-value">{{ number_format($stats['max_attempts']) }}</span>
            <span class="stat-hint">Worst code in window</span>
        </div>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Codes requested per day</h2>
                <span class="cell-sub">{{ $from->format('M j') }} – {{ $to->format('M j, Y') }}</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.chart', ['series' => $series, 'label' => 'OTP requests'])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Codes verified per day</h2>
                <span class="cell-sub">{{ $from->format('M j') }} – {{ $to->format('M j, Y') }}</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.chart', ['series' => $verifiedSeries, 'label' => 'Verified OTPs'])
            </div>
        </section>
    </div>

    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:16px;">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Verification outcomes</h2>
                <span class="cell-sub">Codes in window</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $stateItems])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Attempt distribution</h2>
                <span class="cell-sub">Verification tries per code</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $attemptItems])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Top phone numbers</h2>
                <span class="cell-sub">By codes requested</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $phoneItems])
            </div>
        </section>
    </div>
@endsection
