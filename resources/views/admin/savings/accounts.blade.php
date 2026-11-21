@extends('admin.layouts.app')

@section('title', 'Savings accounts')
@section('heading', 'Savings')
@section('subheading', 'Every customer balance, lock term and account status')

@section('content')
    @include('admin.savings.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Accounts</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">All savings accounts</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Active</span>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <span class="stat-hint">Currently earning interest</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Matured</span>
            <span class="stat-value">{{ number_format($stats['matured']) }}</span>
            <span class="stat-hint">Awaiting customer withdrawal</span>
        </div>
        <div class="stat">
            <span class="stat-label">Closed</span>
            <span class="stat-value">{{ number_format($stats['closed']) }}</span>
            <span class="stat-hint">Paid out and settled</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Balance held</span>
            <span class="stat-value">{{ number_format($stats['balance']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label(config('atutu.wallet.currency', 'ATT')) }} principal plus interest</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Account roster</h2>
            <div style="display:flex;gap:8px;">
                <a class="btn btn-sm" href="{{ route('admin.savings.accounts.export', request()->query()) }}">Export CSV</a>
                <a class="btn btn-sm" href="{{ route('admin.savings.transactions.index') }}">Transactions</a>
                <a class="btn btn-sm" href="{{ route('admin.savings.plans.index') }}">Plans</a>
            </div>
        </div>
        <form class="filters" method="GET" action="{{ route('admin.savings.accounts.index') }}">
            <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Number, account or customer">
            <select class="select" name="status" onchange="this.form.submit()">
                <option value="">All statuses</option>
                @foreach (\App\Modules\Savings\Models\SavingsAccount::STATUSES as $option)
                    <option value="{{ $option }}" @selected($status === $option)>{{ ucfirst($option) }}</option>
                @endforeach
            </select>
            <select class="select" name="plan" onchange="this.form.submit()">
                <option value="">All plans</option>
                @foreach ($plans as $plan)
                    <option value="{{ $plan->id }}" @selected((string) $planId === (string) $plan->id)>{{ $plan->name }}</option>
                @endforeach
            </select>
            <button class="btn" type="submit">Filter</button>
            @if ($search !== '' || $status !== '' || $planId !== null)
                <a class="btn btn-muted" href="{{ route('admin.savings.accounts.index') }}">Reset</a>
            @endif
        </form>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Account</th>
                        <th>Customer</th>
                        <th>Plan</th>
                        <th class="num">Principal</th>
                        <th class="num">Accrued</th>
                        <th class="num">Balance</th>
                        <th>Status</th>
                        <th>Opened</th>
                        <th>Maturity</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($accounts as $account)
                        <tr>
                            <td>
                                <a class="mono" href="{{ route('admin.savings.accounts.show', $account) }}">{{ $account->number }}</a>
                                <div class="cell-sub">{{ $account->name }}</div>
                            </td>
                            <td>
                                <div class="cell-main">{{ $account->user?->displayName() ?? 'Deleted member' }}</div>
                                <div class="cell-sub mono">{{ $account->user?->phone }}</div>
                            </td>
                            <td>
                                <div class="cell-main">{{ $account->plan?->name ?? 'Deleted plan' }}</div>
                                <div class="cell-sub">{{ $account->term_days > 0 ? $account->term_days.' '.($account->term_days === 1 ? 'day' : 'days') : 'Flexible' }}</div>
                            </td>
                            <td class="num">{{ number_format($account->principal) }}</td>
                            <td class="num">{{ number_format($account->interest_accrued) }}</td>
                            <td class="num"><strong>{{ number_format($account->balance()) }}</strong></td>
                            <td>
                                <span class="badge {{ $account->status === 'active' ? 'is-green' : ($account->status === 'matured' ? 'is-amber' : 'is-gray') }}">
                                    {{ ucfirst($account->status) }}
                                </span>
                            </td>
                            <td class="cell-sub">{{ $account->opened_at?->format('M j, Y') ?? '—' }}</td>
                            <td class="cell-sub">{{ $account->maturity_at?->format('M j, Y') ?? 'Flexible' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="9" class="empty">No savings accounts match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $accounts])
        </div>
    </section>
@endsection
