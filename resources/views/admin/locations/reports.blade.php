@extends('admin.layouts.app')

@section('title', 'Location reports')
@section('heading', 'Locations')
@section('subheading', 'Activity trends, top screens and networks')

@section('content')
    @include('admin.locations.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Pings</span>
            <span class="stat-value">{{ number_format((int) ($summary->pings ?? 0)) }}</span>
            <span class="stat-hint">In the selected window</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Members</span>
            <span class="stat-value">{{ number_format((int) ($summary->users ?? 0)) }}</span>
            <span class="stat-hint">Unique opted-in members</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Devices</span>
            <span class="stat-value">{{ number_format((int) ($summary->devices ?? 0)) }}</span>
            <span class="stat-hint">Unique installs</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Screens</span>
            <span class="stat-value">{{ number_format((int) ($summary->screens ?? 0)) }}</span>
            <span class="stat-hint">Distinct screens</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Avg accuracy</span>
            <span class="stat-value">{{ $summary && $summary->accuracy !== null ? number_format((float) $summary->accuracy, 1).' m' : '—' }}</span>
            <span class="stat-hint">Reported GPS accuracy</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Daily pings</h2>
            <div class="profile-actions">
                <form class="filters" method="GET" action="{{ route('admin.locations.reports') }}">
                    @include('admin.partials.date-filter')
                    <button class="btn btn-sm" type="submit">Apply</button>
                    @if (request('from') || request('to'))
                        <a class="btn btn-sm btn-muted" href="{{ route('admin.locations.reports') }}">Reset</a>
                    @endif
                </form>
                <a class="btn btn-sm" href="{{ route('admin.locations.export', request()->query()) }}">Export CSV</a>
            </div>
        </div>
        <div class="panel-body">
            @include('admin.partials.chart', ['series' => $series, 'label' => 'Location pings'])
        </div>
    </section>

    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap: 18px;">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Top screens</h2>
                <span class="badge is-gray">by pings</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $topScreens])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Top networks</h2>
                <span class="badge is-gray">by IP</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $topIps])
            </div>
        </section>
    </div>
@endsection
