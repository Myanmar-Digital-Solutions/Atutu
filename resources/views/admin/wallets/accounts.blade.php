@extends('admin.layouts.app')

@section('title', 'Wallets')
@section('heading', 'Wallets')
@section('subheading', 'Balances and ledger activity for every customer')

@section('content')
    @include('admin.wallets.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">Total balance</span>
            <span class="stat-value">{{ number_format($stats['balance']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label(config('atutu.wallet.currency', 'ATT')) }} held by customers</span>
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
        <div class="stat is-violet">
            <span class="stat-label">Opened this month</span>
            <span class="stat-value">{{ number_format($stats['new_this_month']) }}</span>
            <span class="stat-hint">New customer wallets</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.wallets.accounts.index') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search name, phone or username">
                <input class="input" type="number" name="min_balance" value="{{ $minBalance > 0 ? $minBalance : '' }}" min="0" placeholder="Min balance">
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="" @selected($status === '')>All statuses</option>
                    <option value="active" @selected($status === 'active')>Active</option>
                    <option value="frozen" @selected($status === 'frozen')>Frozen</option>
                </select>
                <select class="select" name="sort" onchange="this.form.submit()">
                    <option value="balance" @selected($sort === 'balance')>Highest balance</option>
                    <option value="newest" @selected($sort === 'newest')>Newest wallets</option>
                    <option value="oldest" @selected($sort === 'oldest')>Oldest wallets</option>
                    <option value="transactions" @selected($sort === 'transactions')>Most active</option>
                </select>
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $minBalance > 0 || $status !== '' || request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route('admin.wallets.accounts.index') }}">Reset</a>
                @endif
            </form>
            <div style="display:flex;gap:8px;align-items:center;">
                <a class="btn btn-sm" href="{{ route('admin.wallets.export', request()->query()) }}">Export CSV</a>
                <span class="badge is-gray">{{ number_format($wallets->total()) }} wallets</span>
            </div>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Customer</th>
                        <th class="num">Balance</th>
                        <th>Status</th>
                        <th class="num">Transactions</th>
                        <th>Opened</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($wallets as $wallet)
                        <tr>
                            <td>
                                <div class="user-cell">
                                    <x-admin-avatar :user="$wallet->user" size="sm" />
                                    <div>
                                        <div class="cell-main"><a href="{{ route('admin.wallets.show', $wallet) }}">{{ $wallet->user?->displayName() ?? 'Deleted member' }}</a></div>
                                        <div class="cell-sub mono">{{ $wallet->user?->phone }}</div>
                                    </div>
                                </div>
                            </td>
                            <td class="num"><strong>{{ number_format($wallet->balance) }}</strong> {{ \App\Modules\Wallet\Support\Money::label($wallet->currency) }}</td>
                            <td>
                                <span class="badge {{ $wallet->isRestricted() ? 'is-red' : 'is-green' }}">{{ $wallet->isRestricted() ? 'Frozen' : 'Active' }}</span>
                            </td>
                            <td class="num">{{ number_format($wallet->transactions_count) }}</td>
                            <td class="cell-sub">{{ $wallet->created_at?->format('M j, Y') }}</td>
                            <td><a class="btn btn-sm" href="{{ route('admin.wallets.show', $wallet) }}">Ledger</a></td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No wallets match this search.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $wallets])
        </div>
    </section>
@endsection
