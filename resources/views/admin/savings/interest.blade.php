@extends('admin.layouts.app')

@section('title', 'Savings interest')
@section('heading', 'Savings')
@section('subheading', 'Accrual, payout and interest earned by plan')

@section('content')
    @include('admin.savings.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-violet">
            <span class="stat-label">Accrued outstanding</span>
            <span class="stat-value">{{ number_format($stats['accrued']) }}</span>
            <span class="stat-hint">Owed on open accounts</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Interest paid</span>
            <span class="stat-value">{{ number_format($stats['paid']) }}</span>
            <span class="stat-hint">Lifetime payouts to customers</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Credited in 30 days</span>
            <span class="stat-value">{{ number_format($stats['credited']) }}</span>
            <span class="stat-hint">Accrual and maturity credits</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Accounts earning</span>
            <span class="stat-value">{{ number_format($stats['earning']) }}</span>
            <span class="stat-hint">Active accounts accruing interest</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Interest credited per day</h2>
            <span class="badge is-gray">Accrual runs every 10 minutes</span>
        </div>
        <div class="panel-body">
            @include('admin.partials.chart', ['series' => $series, 'label' => 'Interest credited'])
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Accrued interest by plan</h2>
            <span class="cell-sub">Open accounts only</span>
        </div>
        <div class="panel-body">
            @include('admin.partials.bar-list', ['items' => $byPlan])
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Recent interest credits</h2>
            <a class="btn btn-sm" href="{{ route('admin.savings.transactions.index', ['type' => 'interest']) }}">View ledger</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Account</th>
                        <th>Customer</th>
                        <th class="num">Amount</th>
                        <th class="num">Balance after</th>
                        <th>Description</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($transactions as $transaction)
                        <tr data-record="{{ route('admin.records.show', ['savings-transaction', $transaction->id]) }}">
                            <td>
                                <div class="cell-main">{{ $transaction->created_at?->format('M j, Y') }}</div>
                                <div class="cell-sub">{{ $transaction->created_at?->format('H:i') }}</div>
                            </td>
                            <td>
                                @if ($transaction->account)
                                    <a class="mono" href="{{ route('admin.savings.accounts.show', $transaction->account) }}">{{ $transaction->account->number }}</a>
                                    <div class="cell-sub">{{ $transaction->account->name }}</div>
                                @else
                                    <span class="cell-sub">Deleted account</span>
                                @endif
                            </td>
                            <td>
                                <div class="cell-main">{{ $transaction->user?->displayName() ?? 'Deleted member' }}</div>
                                <div class="cell-sub mono">{{ $transaction->user?->phone }}</div>
                            </td>
                            <td class="num"><strong>{{ number_format($transaction->amount) }}</strong></td>
                            <td class="num">{{ number_format($transaction->balance_after) }}</td>
                            <td class="cell-sub">{{ $transaction->description }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No interest has been credited yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $transactions])
        </div>
    </section>
@endsection
