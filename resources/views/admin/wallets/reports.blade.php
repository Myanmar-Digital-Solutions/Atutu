@extends('admin.layouts.app')

@section('title', 'Wallet reports')
@section('heading', 'Wallets')
@section('subheading', 'Ledger volume, reasons and balances for the selected window')

@section('content')
    @include('admin.wallets.partials.tabs')

    <section class="panel">
        <div class="panel-body">
            <form class="filters" method="GET" action="{{ route('admin.wallets.reports') }}">
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Apply</button>
                <a class="btn btn-muted" href="{{ route('admin.wallets.reports') }}">Last 30 days</a>
                <span class="cell-sub">{{ $from->format('M j, Y') }} – {{ $to->format('M j, Y') }}</span>
            </form>
        </div>
    </section>

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Ledger entries</span>
            <span class="stat-value">{{ number_format($stats['entries']) }}</span>
            <span class="stat-hint">Posted in this window</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Credits</span>
            <span class="stat-value">{{ number_format($stats['credits']) }}</span>
            <span class="stat-hint">Money into wallets</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Debits</span>
            <span class="stat-value">{{ number_format($stats['debits']) }}</span>
            <span class="stat-hint">Money out of wallets</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Net movement</span>
            <span class="stat-value">{{ number_format($stats['net']) }}</span>
            <span class="stat-hint">Credits minus debits</span>
        </div>
        <div class="stat">
            <span class="stat-label">Active wallets</span>
            <span class="stat-value">{{ number_format($stats['wallets']) }}</span>
            <span class="stat-hint">Distinct wallets moved</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Average entry</span>
            <span class="stat-value">{{ number_format($stats['average']) }}</span>
            <span class="stat-hint">Per posting</span>
        </div>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Entries per day</h2>
            </div>
            <div class="panel-body">
                @include('admin.partials.chart', ['series' => $series, 'label' => 'Ledger entries'])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Amount moved per day</h2>
            </div>
            <div class="panel-body">
                @include('admin.partials.chart', ['series' => $volumeSeries, 'label' => 'Amount moved'])
            </div>
        </section>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Largest balances</h2>
                <span class="badge is-gray">All time</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $topBalances])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Movement by reason</h2>
                <span class="badge is-gray">Top {{ $reasons->count() }}</span>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Reason</th>
                            <th class="num">Entries</th>
                            <th class="num">Credits</th>
                            <th class="num">Debits</th>
                            <th class="num">Net</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($reasons as $reason)
                            <tr>
                                <td class="cell-main">{{ ucfirst(str_replace('_', ' ', $reason->reason)) }}</td>
                                <td class="num">{{ number_format($reason->entries) }}</td>
                                <td class="num">{{ number_format($reason->credited) }}</td>
                                <td class="num">{{ number_format($reason->debited) }}</td>
                                <td class="num"><strong>{{ number_format($reason->credited - $reason->debited) }}</strong></td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="empty">No wallet activity in this window.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">System accounts</h2>
            <a class="btn btn-sm" href="{{ route('admin.wallets.system.index') }}">All accounts</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Account</th>
                        <th>Code</th>
                        <th class="num">Balance</th>
                        <th class="num">Entries</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($systemAccounts as $account)
                        <tr>
                            <td class="cell-main">{{ $account->label() }}</td>
                            <td class="cell-sub mono">{{ $account->code }}</td>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format($account->balance, $account->currency) }}</td>
                            <td class="num">{{ number_format($account->transactions_count) }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="empty">No system accounts configured.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
