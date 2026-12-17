@extends('admin.layouts.app')

@section('title', 'Savings transactions')
@section('heading', 'Savings')
@section('subheading', 'Deposits, interest credits and withdrawals across every account')

@section('content')
    @include('admin.savings.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">Deposits</span>
            <span class="stat-value">{{ number_format($stats['deposits']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label(config('atutu.wallet.currency', 'ATT')) }} moved into savings</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Withdrawals</span>
            <span class="stat-value">{{ number_format($stats['withdrawals']) }}</span>
            <span class="stat-hint">Principal and interest paid out</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Interest credited</span>
            <span class="stat-value">{{ number_format($stats['interest']) }}</span>
            <span class="stat-hint">Accrued and maturity credits</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Ledger entries</span>
            <span class="stat-value">{{ number_format($stats['entries']) }}</span>
            <span class="stat-hint">Every savings movement</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Transaction ledger</h2>
            <div style="display:flex;gap:8px;">
                <a class="btn btn-sm" href="{{ route('admin.savings.transactions.export', request()->query()) }}">Export CSV</a>
                <a class="btn btn-sm" href="{{ route('admin.savings.accounts.index') }}">Accounts</a>
            </div>
        </div>
        <form class="filters" method="GET" action="{{ route('admin.savings.transactions.index') }}">
            <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Account number or customer">
            <select class="select" name="type" onchange="this.form.submit()">
                <option value="">All types</option>
                @foreach (\App\Modules\Savings\Models\SavingsTransaction::TYPES as $option)
                    <option value="{{ $option }}" @selected($type === $option)>{{ ucfirst($option) }}</option>
                @endforeach
            </select>
            @include('admin.partials.date-filter')
            <button class="btn" type="submit">Filter</button>
            @if ($search !== '' || $type !== '' || request('from') || request('to'))
                <a class="btn btn-muted" href="{{ route('admin.savings.transactions.index') }}">Reset</a>
            @endif
        </form>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Type</th>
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
                                <span class="badge {{ match ($transaction->type) {
                                    'deposit' => 'is-green',
                                    'interest' => 'is-violet',
                                    'withdrawal' => 'is-red',
                                    default => 'is-gray',
                                } }}">{{ ucfirst($transaction->type) }}</span>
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
                            <td colspan="7" class="empty">No transactions match this filter.</td>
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
