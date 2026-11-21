@extends('admin.layouts.app')

@section('title', 'Wallets')
@section('heading', 'Wallets')
@section('subheading', 'Balances, top-ups and the double-entry ledger')

@section('content')
    @include('admin.wallets.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">Total wallet balance</span>
            <span class="stat-value">{{ number_format($stats['balance']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label(config('atutu.wallet.currency', 'ATT')) }} held by customers</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Lifetime credits</span>
            <span class="stat-value">{{ number_format($stats['credited']) }}</span>
            <span class="stat-hint">Top-ups, refunds and adjustments</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Lifetime debits</span>
            <span class="stat-value">{{ number_format($stats['debited']) }}</span>
            <span class="stat-hint">Purchases and payouts</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Funded wallets</span>
            <span class="stat-value">{{ number_format($stats['funded']) }}</span>
            <span class="stat-hint">of {{ number_format($stats['wallets']) }} total@if ($stats['frozen'] > 0) · {{ number_format($stats['frozen']) }} frozen@endif</span>
        </div>
        <div class="stat">
            <span class="stat-label">Average balance</span>
            <span class="stat-value">{{ number_format($stats['avg']) }}</span>
            <span class="stat-hint">Per wallet</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Ledger entries</span>
            <span class="stat-value">{{ number_format($stats['entries']) }}</span>
            <span class="stat-hint">All wallet movements</span>
        </div>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Wallet activity</h2>
                <a class="btn btn-sm" href="{{ route('admin.wallets.transactions.index') }}">Ledger</a>
            </div>
            <div class="panel-body">
                @include('admin.partials.chart', ['series' => $series, 'label' => 'Wallet entries'])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Wallet volume</h2>
                <a class="btn btn-sm" href="{{ route('admin.wallets.reports') }}">Reports</a>
            </div>
            <div class="panel-body">
                @include('admin.partials.chart', ['series' => $volumeSeries, 'label' => 'Amount moved'])
            </div>
        </section>
    </div>

    <div class="queue-grid">
        <section class="panel queue-card">
            <div class="panel-head">
                <h2 class="panel-title">Withdrawals to release</h2>
                <span class="badge {{ $queues['withdrawals'] > 0 ? 'is-amber' : 'is-gray' }}">
                    {{ number_format($queues['withdrawals']) }} · {{ number_format($queues['withdrawal_amount']) }}
                </span>
            </div>
            <div class="panel-body flush">
                @forelse ($pendingWithdrawals as $withdrawal)
                    <div class="list-row">
                        <x-admin-avatar :user="$withdrawal->user" size="sm" />
                        <div class="list-main">
                            <div class="cell-main">
                                <a href="{{ route('admin.wallets.withdrawals.index', ['status' => 'pending']) }}">{{ $withdrawal->user?->displayName() ?? 'Deleted member' }}</a>
                            </div>
                            <div class="cell-sub mono">{{ $withdrawal->number }} · {{ $withdrawal->created_at?->diffForHumans() }}</div>
                        </div>
                        <strong>{{ number_format($withdrawal->amount) }}</strong>
                    </div>
                @empty
                    <div class="queue-empty">No withdrawals waiting for approval.</div>
                @endforelse
            </div>
            <div class="panel-foot">
                <a class="btn btn-sm" href="{{ route('admin.wallets.withdrawals.index') }}">Open withdrawal queue</a>
            </div>
        </section>

        <section class="panel queue-card">
            <div class="panel-head">
                <h2 class="panel-title">Manual top-ups to review</h2>
                <span class="badge {{ $queues['topups'] > 0 ? 'is-amber' : 'is-gray' }}">
                    {{ number_format($queues['topups']) }} · {{ number_format($queues['topup_amount']) }}
                </span>
            </div>
            <div class="panel-body flush">
                @forelse ($pendingTopUps as $payment)
                    <div class="list-row">
                        <x-admin-avatar :user="$payment->user" size="sm" />
                        <div class="list-main">
                            <div class="cell-main">
                                <a href="{{ route('admin.approvals.index', ['tab' => 'topups']) }}">{{ $payment->user?->displayName() ?? 'Deleted member' }}</a>
                            </div>
                            <div class="cell-sub">{{ $payment->paymentMethod?->label() ?? 'Manual transfer' }} · {{ $payment->created_at?->diffForHumans() }}</div>
                        </div>
                        <strong>{{ number_format($payment->amount) }}</strong>
                    </div>
                @empty
                    <div class="queue-empty">No manual top-ups waiting for review.</div>
                @endforelse
            </div>
            <div class="panel-foot">
                <a class="btn btn-sm" href="{{ route('admin.approvals.index', ['tab' => 'topups']) }}">Open approvals</a>
            </div>
        </section>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Largest balances</h2>
                <a class="btn btn-sm" href="{{ route('admin.wallets.accounts.index') }}">All wallets</a>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $topBalances])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Latest ledger entries</h2>
                <a class="btn btn-sm" href="{{ route('admin.wallets.transactions.index') }}">Full ledger</a>
            </div>
            <div class="panel-body flush">
                @forelse ($recentTransactions as $transaction)
                    <div class="list-row">
                        <div class="list-main">
                            <div class="cell-main">
                                {{ $transaction->user?->displayName() ?? 'Deleted member' }}
                                <span class="badge {{ $transaction->type === 'credit' ? 'is-green' : 'is-red' }} tiny">{{ ucfirst($transaction->type) }}</span>
                            </div>
                            <div class="cell-sub">
                                {{ ucfirst(str_replace('_', ' ', $transaction->reason)) }}
                                · {{ $transaction->created_at?->format('M j, H:i') }}
                            </div>
                        </div>
                        <strong>{{ $transaction->type === 'credit' ? '+' : '−' }}{{ number_format($transaction->amount) }}</strong>
                    </div>
                @empty
                    <div class="queue-empty">No wallet activity yet.</div>
                @endforelse
            </div>
        </section>
    </div>

    @if ($systemAccounts->isNotEmpty())
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">System accounts</h2>
                <a class="btn btn-sm" href="{{ route('admin.wallets.system.index') }}">Manage accounts</a>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Account</th>
                            <th>Code</th>
                            <th class="num">Balance</th>
                            <th class="num">Entries</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($systemAccounts as $account)
                            <tr>
                                <td class="cell-main">{{ $account->label() }}</td>
                                <td class="cell-sub mono">{{ $account->code }}</td>
                                <td class="num"><strong>{{ number_format($account->balance) }}</strong> {{ \App\Modules\Wallet\Support\Money::label($account->currency) }}</td>
                                <td class="num">{{ number_format($account->transactions_count) }}</td>
                                <td><a class="btn btn-sm" href="{{ route('admin.wallets.show', $account) }}">Ledger</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif
@endsection
