@extends('admin.layouts.app')

@section('title', 'Loyalty points')
@section('heading', 'Loyalty')
@section('subheading', 'Program health, member balances and point activity at a glance')

@section('content')
    @include('admin.loyalty.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-amber">
            <span class="stat-label">Points outstanding</span>
            <span class="stat-value">{{ number_format($stats['outstanding']) }}</span>
            <span class="stat-hint">Redeemable across all accounts</span>
        </div>
        <div class="stat">
            <span class="stat-label">Members with points</span>
            <span class="stat-value">{{ number_format($stats['members']) }}</span>
            <span class="stat-hint">Positive balances</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Lifetime awarded</span>
            <span class="stat-value">{{ number_format($stats['lifetime']) }}</span>
            <span class="stat-hint">Points ever issued</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Redeemed</span>
            <span class="stat-value">{{ number_format($stats['redeemed']) }}</span>
            <span class="stat-hint">Spent at checkout</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Adjustments (30d)</span>
            <span class="stat-value">{{ number_format($stats['adjustments_30d']) }}</span>
            <span class="stat-hint">Manual admin changes</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Average balance</span>
            <span class="stat-value">{{ number_format($stats['avg']) }}</span>
            <span class="stat-hint">Per account</span>
        </div>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Point activity</h2>
                <a class="btn btn-sm" href="{{ route('admin.loyalty.reports') }}">Reports</a>
            </div>
            <div class="panel-body">
                @include('admin.partials.chart', ['series' => $series, 'label' => 'Loyalty entries'])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Largest balances</h2>
                <a class="btn btn-sm" href="{{ route('admin.loyalty.accounts') }}">All accounts</a>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $topAccounts])
            </div>
        </section>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Members by tier</h2>
                <a class="btn btn-sm" href="{{ route('admin.loyalty.tiers') }}">Tier rules</a>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $tierBreakdown])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Recent ledger</h2>
                <a class="btn btn-sm" href="{{ route('admin.loyalty.transactions') }}">All transactions</a>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Customer</th>
                            <th class="num">Points</th>
                            <th>Reason</th>
                            <th>Date</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($recentTransactions as $transaction)
                            <tr data-record="{{ route('admin.records.show', ['loyalty-transaction', $transaction->id]) }}">
                                <td>
                                    @if ($transaction->user)
                                        <a class="cell-main" href="{{ route('admin.loyalty.show', $transaction->user_id) }}">{{ $transaction->user->displayName() }}</a>
                                    @else
                                        <div class="cell-main">Deleted member</div>
                                    @endif
                                    <div class="cell-sub mono">#{{ $transaction->user_id }}</div>
                                </td>
                                <td class="num">
                                    <span class="badge {{ $transaction->points >= 0 ? 'is-green' : 'is-red' }}">
                                        {{ $transaction->points >= 0 ? '+' : '−' }}{{ number_format(abs($transaction->points)) }}
                                    </span>
                                </td>
                                <td class="cell-sub">{{ ucfirst($transaction->reason) }}</td>
                                <td class="cell-sub">{{ $transaction->created_at?->format('M j, H:i') }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4" class="empty">No points activity yet.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>
@endsection
