@extends('admin.layouts.app')

@section('title', 'Loyalty reports')
@section('heading', 'Loyalty')
@section('subheading', 'Points issued and spent, sources and top earners for the selected window')

@php
    $bucketLabels = [
        'order' => 'Shop orders',
        'donation' => 'Donations',
        'membership' => 'Memberships',
        'wallet_transfer' => 'Wallet transfers',
        'wallet_payment' => 'Wallet payments',
        'earned' => 'Earned',
        'redeemed' => 'Redeemed',
        'refunded' => 'Refunded',
        'reversed' => 'Reversed',
        'adjustment' => 'Manual adjustments',
    ];
@endphp

@section('content')
    @include('admin.loyalty.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Ledger entries</span>
            <span class="stat-value">{{ number_format($stats['entries']) }}</span>
            <span class="stat-hint">In this window</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Points issued</span>
            <span class="stat-value">{{ number_format($stats['issued']) }}</span>
            <span class="stat-hint">Positive movements</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Points spent</span>
            <span class="stat-value">{{ number_format($stats['spent']) }}</span>
            <span class="stat-hint">Negative movements</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Net movement</span>
            <span class="stat-value">{{ $stats['net'] >= 0 ? '+' : '−' }}{{ number_format(abs($stats['net'])) }}</span>
            <span class="stat-hint">Issued minus spent</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Active members</span>
            <span class="stat-value">{{ number_format($stats['members']) }}</span>
            <span class="stat-hint">With ledger activity</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Net per member</span>
            <span class="stat-value">{{ number_format($stats['avg']) }}</span>
            <span class="stat-hint">Average movement</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.loyalty.reports') }}">
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Apply</button>
                @if (request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route('admin.loyalty.reports') }}">Reset</a>
                @endif
            </form>
            <a class="btn" href="{{ route('admin.loyalty.reports.export', request()->query()) }}">Export CSV</a>
        </div>
        <div class="panel-body">
            @include('admin.partials.chart', ['series' => $issuedSeries, 'label' => 'Points issued'])
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Points spent</h2>
        </div>
        <div class="panel-body">
            @include('admin.partials.chart', ['series' => $spentSeries, 'label' => 'Points spent'])
        </div>
    </section>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Source breakdown</h2>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Source</th>
                            <th class="num">Entries</th>
                            <th class="num">Issued</th>
                            <th class="num">Spent</th>
                            <th class="num">Net</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($sourceBreakdown as $row)
                            <tr>
                                <td class="cell-main">{{ $bucketLabels[$row->bucket] ?? ucfirst(str_replace('_', ' ', (string) $row->bucket)) }}</td>
                                <td class="num">{{ number_format($row->entries) }}</td>
                                <td class="num">{{ number_format($row->issued) }}</td>
                                <td class="num">{{ number_format($row->spent) }}</td>
                                <td class="num">{{ number_format((int) $row->issued - (int) $row->spent) }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="empty">No point activity in this window.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Top earners</h2>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $topEarners])
            </div>
        </section>
    </div>
@endsection
