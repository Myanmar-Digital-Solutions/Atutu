@extends('admin.layouts.app')

@section('title', 'Savings reports')
@section('heading', 'Savings')
@section('subheading', 'Account growth, cash movement and interest for the selected window')

@section('content')
    @include('admin.savings.partials.tabs')

    <section class="panel">
        <form class="filters" method="GET" action="{{ route('admin.savings.reports') }}">
            @include('admin.partials.date-filter')
            <button class="btn" type="submit">Apply</button>
            <a class="btn btn-muted" href="{{ route('admin.savings.reports') }}">Last 30 days</a>
            <span class="cell-sub">{{ $from->format('M j, Y') }} – {{ $to->format('M j, Y') }}</span>
        </form>
    </section>

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">New accounts</span>
            <span class="stat-value">{{ number_format($stats['new_accounts']) }}</span>
            <span class="stat-hint">Opened in this window</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Deposits</span>
            <span class="stat-value">{{ number_format($stats['deposits']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label(config('atutu.wallet.currency', 'ATT')) }} into savings</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Withdrawals</span>
            <span class="stat-value">{{ number_format($stats['withdrawals']) }}</span>
            <span class="stat-hint">Paid back to customers</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Interest credited</span>
            <span class="stat-value">{{ number_format($stats['interest']) }}</span>
            <span class="stat-hint">Accrual and maturity payouts</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Active now</span>
            <span class="stat-value">{{ number_format($stats['active_now']) }}</span>
            <span class="stat-hint">Accounts earning interest</span>
        </div>
        <div class="stat">
            <span class="stat-label">Balance now</span>
            <span class="stat-value">{{ number_format($stats['balance_now']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label(config('atutu.wallet.currency', 'ATT')) }} principal plus interest</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Deposits per day</h2>
        </div>
        <div class="panel-body">
            @include('admin.partials.chart', ['series' => $depositSeries, 'label' => 'Deposits'])
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Withdrawals per day</h2>
        </div>
        <div class="panel-body">
            @include('admin.partials.chart', ['series' => $withdrawalSeries, 'label' => 'Withdrawals'])
        </div>
    </section>

    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:16px;">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Plan mix</h2>
                <span class="cell-sub">Open accounts by plan</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $planItems])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Status breakdown</h2>
                <span class="cell-sub">All accounts</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $statusItems])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Top savers</h2>
                <span class="cell-sub">By current balance</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $saverItems])
            </div>
        </section>
    </div>
@endsection
