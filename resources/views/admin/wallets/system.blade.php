@extends('admin.layouts.app')

@section('title', 'System accounts')
@section('heading', 'Wallets')
@section('subheading', 'Contra accounts holding the other side of every ledger entry')

@section('content')
    @include('admin.wallets.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Accounts</span>
            <span class="stat-value">{{ number_format($stats['accounts']) }}</span>
            <span class="stat-hint">Gateway, escrow and revenue ledgers</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Combined balance</span>
            <span class="stat-value">{{ number_format($stats['balance']) }}</span>
            <span class="stat-hint">Across all contra accounts</span>
        </div>
        <div class="stat">
            <span class="stat-label">Ledger entries</span>
            <span class="stat-value">{{ number_format($stats['entries']) }}</span>
            <span class="stat-hint">System-side postings</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Lowest balance</span>
            <span class="stat-value">{{ number_format($stats['lowest']) }}</span>
            <span class="stat-hint">Watch for clearing drift</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.wallets.system.index') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search account name or code">
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '')
                    <a class="btn btn-muted" href="{{ route('admin.wallets.system.index') }}">Reset</a>
                @endif
            </form>
            <span class="badge is-gray">Read-only · adjusted via ledger postings</span>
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
                    @forelse ($systemAccounts as $account)
                        <tr>
                            <td class="cell-main">{{ $account->label() }}</td>
                            <td class="cell-sub mono">{{ $account->code }}</td>
                            <td class="num"><strong>{{ number_format($account->balance) }}</strong> {{ \App\Modules\Wallet\Support\Money::label($account->currency) }}</td>
                            <td class="num">{{ number_format($account->transactions_count) }}</td>
                            <td><a class="btn btn-sm" href="{{ route('admin.wallets.show', $account) }}">Ledger</a></td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="empty">No system accounts match this search.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
