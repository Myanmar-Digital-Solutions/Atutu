@extends('admin.layouts.app')

@section('title', 'Savings')
@section('heading', 'Savings')
@section('subheading', 'Plans, locked balances and flexible interest')

@section('content')
    @include('admin.savings.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">Customer savings</span>
            <span class="stat-value">{{ number_format($stats['principal']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label(config('atutu.wallet.currency', 'ATT')) }} principal held</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Accrued interest</span>
            <span class="stat-value">{{ number_format($stats['interest']) }}</span>
            <span class="stat-hint">Owed on open accounts</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Interest paid</span>
            <span class="stat-value">{{ number_format($stats['paid']) }}</span>
            <span class="stat-hint">Lifetime payouts</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Open accounts</span>
            <span class="stat-value">{{ number_format($stats['open']) }}</span>
            <span class="stat-hint">of {{ number_format($stats['accounts']) }} total</span>
        </div>
        <div class="stat">
            <span class="stat-label">Deposits</span>
            <span class="stat-value">{{ number_format($stats['deposits']) }}</span>
            <span class="stat-hint">Lifetime savings deposits</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Matured</span>
            <span class="stat-value">{{ number_format($stats['matured']) }}</span>
            <span class="stat-hint">Awaiting customer withdrawal</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Upcoming maturities</h2>
            <div style="display:flex;gap:8px;">
                <a class="btn btn-sm" href="{{ route('admin.savings.maturities') }}">All maturities</a>
                <a class="btn btn-sm" href="{{ route('admin.savings.plans.index') }}">Plans</a>
            </div>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Account</th>
                        <th>Customer</th>
                        <th>Plan</th>
                        <th class="num">Principal</th>
                        <th>Matures</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($upcoming as $account)
                        <tr>
                            <td>
                                <a class="mono" href="{{ route('admin.savings.accounts.show', $account) }}">{{ $account->number }}</a>
                                <div class="cell-sub">{{ $account->name }}</div>
                            </td>
                            <td>
                                <div class="cell-main">{{ $account->user?->displayName() ?? 'Deleted member' }}</div>
                                <div class="cell-sub mono">{{ $account->user?->phone }}</div>
                            </td>
                            <td>{{ $account->plan?->name ?? 'Deleted plan' }}</td>
                            <td class="num">{{ number_format($account->principal) }}</td>
                            <td>
                                <div class="cell-main">{{ $account->maturity_at?->format('M j, Y') }}</div>
                                <div class="cell-sub">
                                    @if ($account->maturity_at?->isPast())
                                        Due for payout
                                    @else
                                        @php($daysLeft = (int) ceil(now()->diffInDays($account->maturity_at)))
                                        {{ $daysLeft }} {{ $daysLeft === 1 ? 'day' : 'days' }} left
                                    @endif
                                </div>
                            </td>
                            <td>
                                <span class="badge {{ $account->status === 'active' ? 'is-green' : 'is-amber' }}">
                                    {{ ucfirst($account->status) }}
                                </span>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No locked savings are approaching maturity.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Recent accounts</h2>
            <a class="btn btn-sm" href="{{ route('admin.savings.accounts.index') }}">View all accounts</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Account</th>
                        <th>Customer</th>
                        <th class="num">Principal</th>
                        <th class="num">Balance</th>
                        <th>Status</th>
                        <th>Matures</th>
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
                            <td class="num">{{ number_format($account->principal) }}</td>
                            <td class="num"><strong>{{ number_format($account->balance()) }}</strong> {{ \App\Modules\Wallet\Support\Money::label($account->currency) }}</td>
                            <td>
                                <span class="badge {{ $account->status === 'active' ? 'is-green' : ($account->status === 'matured' ? 'is-amber' : 'is-gray') }}">
                                    {{ ucfirst($account->status) }}
                                </span>
                            </td>
                            <td class="cell-sub">{{ $account->maturity_at?->format('M j, Y') ?? 'Flexible' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No savings accounts yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
