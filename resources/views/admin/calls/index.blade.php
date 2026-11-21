@extends('admin.layouts.app')

@section('title', 'Calls')
@section('heading', 'Calls')
@section('subheading', 'Call activity across all conversations')

@section('content')
    @include('admin.calls.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Total calls</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">All time</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Live now</span>
            <span class="stat-value">{{ number_format($stats['live']) }}</span>
            <span class="stat-hint">{{ number_format($stats['ringing']) }} ringing</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Ended today</span>
            <span class="stat-value">{{ number_format($stats['ended_today']) }}</span>
            <span class="stat-hint">Completed since midnight</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Avg duration</span>
            <span class="stat-value">{{ intdiv($stats['avg_duration'], 60) }}:{{ str_pad((string) ($stats['avg_duration'] % 60), 2, '0', STR_PAD_LEFT) }}</span>
            <span class="stat-hint">Answered calls, recent 1k</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Video calls</span>
            <span class="stat-value">{{ number_format($stats['video']) }}</span>
            <span class="stat-hint">{{ number_format($stats['group']) }} group calls</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Missed</span>
            <span class="stat-value">{{ number_format($stats['missed']) }}</span>
            <span class="stat-hint">Rejected, cancelled or timed out</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Calls per day</h2>
            <div style="display:flex;gap:8px;">
                <a class="btn btn-sm" href="{{ route('admin.calls.live') }}">Live board</a>
                <a class="btn btn-sm" href="{{ route('admin.calls.reports') }}">Reports</a>
            </div>
        </div>
        <div class="panel-body">
            @include('admin.partials.chart', ['series' => $series, 'label' => 'Calls'])
        </div>
    </section>

    @if ($reasonBreakdown->isNotEmpty())
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">How calls end</h2>
                <span class="badge is-gray">{{ number_format($reasonBreakdown->sum()) }} ended calls</span>
            </div>
            @include('admin.partials.bar-list', ['items' => $reasonBreakdown->map(fn ($total, $reason) => ['label' => ucfirst(str_replace('_', ' ', $reason)), 'value' => $total, 'tone' => in_array($reason, ['rejected', 'cancelled', 'no_answer', 'timeout', 'declined'], true) ? 'is-amber' : 'is-green'])->values()->all()])
        </section>
    @endif

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Recent calls</h2>
            <div style="display:flex;gap:8px;">
                <a class="btn btn-sm" href="{{ route('admin.calls.missed') }}">Missed</a>
                <a class="btn btn-sm" href="{{ route('admin.calls.history') }}">View all</a>
            </div>
        </div>

        @include('admin.calls.partials.table', ['calls' => $recentCalls, 'empty' => 'No calls have been made yet.'])
    </section>
@endsection
