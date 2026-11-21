@extends('admin.layouts.app')

@section('title', 'Call reports')
@section('heading', 'Calls')
@section('subheading', 'Volume, duration and audience activity for the selected window')

@section('content')
    @include('admin.calls.partials.tabs')

    <section class="panel">
        <div class="panel-body">
            <form class="filters" method="GET" action="{{ route('admin.calls.reports') }}">
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Apply</button>
                <a class="btn btn-muted" href="{{ route('admin.calls.reports') }}">Last 30 days</a>
                <span class="cell-sub">{{ $from->format('M j, Y') }} – {{ $to->format('M j, Y') }}</span>
            </form>
        </div>
    </section>

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Calls</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">Created in this window</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Answered</span>
            <span class="stat-value">{{ number_format($stats['answered']) }}</span>
            <span class="stat-hint">{{ $stats['answer_rate'] }}% answer rate</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Missed</span>
            <span class="stat-value">{{ number_format($stats['missed']) }}</span>
            <span class="stat-hint">{{ $stats['miss_rate'] }}% of all calls</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Avg duration</span>
            <span class="stat-value">{{ intdiv($stats['avg_duration'], 60) }}:{{ str_pad((string) ($stats['avg_duration'] % 60), 2, '0', STR_PAD_LEFT) }}</span>
            <span class="stat-hint">Answered calls</span>
        </div>
        <div class="stat">
            <span class="stat-label">Talk time</span>
            <span class="stat-value">{{ intdiv($stats['talk_time'], 3600) }}h {{ str_pad((string) intdiv($stats['talk_time'] % 3600, 60), 2, '0', STR_PAD_LEFT) }}m</span>
            <span class="stat-hint">Total connected time</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Video calls</span>
            <span class="stat-value">{{ number_format($stats['video']) }}</span>
            <span class="stat-hint">{{ $stats['video_share'] }}% of calls · {{ number_format($stats['group']) }} group</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Calls per day</h2>
            <span class="cell-sub">{{ $from->format('M j') }} – {{ $to->format('M j, Y') }}</span>
        </div>
        <div class="panel-body">
            @include('admin.partials.chart', ['series' => $series, 'label' => 'Calls'])
        </div>
    </section>

    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:16px;">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Busiest hours</h2>
                <span class="cell-sub">Top 8 by call volume</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $hourItems])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">How calls end</h2>
                <span class="cell-sub">Ended calls in window</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $reasonItems])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Media mix</h2>
                <span class="cell-sub">Audio vs video</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $mediaItems])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Call types</h2>
                <span class="cell-sub">Direct vs group</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $typeItems])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Top callers</h2>
                <span class="cell-sub">By calls started</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $callerItems])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Most called</h2>
                <span class="cell-sub">By calls received</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $calleeItems])
            </div>
        </section>
    </div>
@endsection
