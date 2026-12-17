@extends('admin.layouts.app')

@section('title', 'Wallet ledger')
@section('heading', 'Wallets')
@section('subheading', 'Every double-entry movement across customer wallets')

@section('content')
    @include('admin.wallets.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Ledger entries</span>
            <span class="stat-value">{{ number_format($stats['entries']) }}</span>
            <span class="stat-hint">Matching the current filters</span>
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
            <span class="stat-label">Wallets touched</span>
            <span class="stat-value">{{ number_format($stats['wallets']) }}</span>
            <span class="stat-hint">Distinct balances moved</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.wallets.transactions.index') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search customer or description">
                <select class="select" name="type" onchange="this.form.submit()">
                    <option value="" @selected($type === '')>Both directions</option>
                    <option value="credit" @selected($type === 'credit')>Credits only</option>
                    <option value="debit" @selected($type === 'debit')>Debits only</option>
                </select>
                <select class="select" name="reason" onchange="this.form.submit()">
                    <option value="" @selected($reason === '')>All reasons</option>
                    @foreach ($reasons as $option)
                        <option value="{{ $option }}" @selected($reason === $option)>{{ ucfirst(str_replace('_', ' ', $option)) }}</option>
                    @endforeach
                </select>
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $type !== '' || $reason !== '' || request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route('admin.wallets.transactions.index') }}">Reset</a>
                @endif
            </form>
            <span class="badge is-gray">{{ number_format($transactions->total()) }} entries</span>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Entry</th>
                        <th>Customer</th>
                        <th>Type</th>
                        <th>Reason</th>
                        <th class="num">Amount</th>
                        <th class="num">Balance after</th>
                        <th>Reference</th>
                        <th>Counterparty</th>
                        <th>Date</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($transactions as $transaction)
                        <tr data-record="{{ route('admin.records.show', ['wallet-transaction', $transaction->id]) }}">
                            <td class="cell-main mono">#{{ $transaction->id }}</td>
                            <td>
                                @if ($transaction->user)
                                    <a class="cell-main" href="{{ route('admin.users.show', $transaction->user_id) }}">{{ $transaction->user->displayName() }}</a>
                                    <div class="cell-sub mono">{{ $transaction->user->phone }}</div>
                                @else
                                    <span class="cell-sub">Deleted member</span>
                                @endif
                            </td>
                            <td>
                                <span class="badge {{ $transaction->type === 'credit' ? 'is-green' : 'is-red' }}">{{ ucfirst($transaction->type) }}</span>
                            </td>
                            <td class="cell-sub">
                                {{ ucfirst(str_replace('_', ' ', $transaction->reason)) }}
                                @if ($transaction->description)
                                    <div style="margin-top: 1px;">{{ $transaction->description }}</div>
                                @endif
                            </td>
                            <td class="num"><strong>{{ $transaction->type === 'credit' ? '+' : '−' }}{{ number_format($transaction->amount) }}</strong></td>
                            <td class="num">{{ number_format($transaction->balance_after) }}</td>
                            <td class="cell-sub mono">
                                @if ($transaction->reference_type)
                                    {{ class_basename($transaction->reference_type) }} #{{ $transaction->reference_id }}
                                @else
                                    —
                                @endif
                            </td>
                            <td class="cell-sub">
                                @if ($transaction->counterpartyWallet)
                                    @if ($transaction->counterpartyWallet->isSystem())
                                        {{ $transaction->counterpartyWallet->label() }}
                                        <div class="mono">{{ $transaction->counterpartyWallet->code }}</div>
                                    @else
                                        <a href="{{ route('admin.wallets.show', $transaction->counterpartyWallet) }}">{{ $transaction->counterpartyWallet->user?->displayName() ?? 'Deleted member' }}</a>
                                    @endif
                                @else
                                    —
                                @endif
                            </td>
                            <td class="cell-sub">{{ $transaction->created_at?->format('M j, Y H:i') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="9" class="empty">No ledger entries match this filter.</td>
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
