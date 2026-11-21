@extends('admin.layouts.app')

@section('title', 'Savings maturities')
@section('heading', 'Savings')
@section('subheading', 'Locked accounts reaching maturity and payouts awaiting withdrawal')

@section('content')
    @include('admin.savings.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-amber">
            <span class="stat-label">Due this week</span>
            <span class="stat-value">{{ number_format($stats['due_week']) }}</span>
            <span class="stat-hint">Locked accounts maturing in 7 days</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Due in 30 days</span>
            <span class="stat-value">{{ number_format($stats['due_month']) }}</span>
            <span class="stat-hint">Rolling maturity window</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Matured</span>
            <span class="stat-value">{{ number_format($stats['matured']) }}</span>
            <span class="stat-hint">Awaiting customer withdrawal</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Locked principal</span>
            <span class="stat-value">{{ number_format($stats['locked_principal']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label(config('atutu.wallet.currency', 'ATT')) }} maturing within 30 days</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Maturity schedule</h2>
            <div style="display:flex;gap:8px;">
                <a class="btn btn-sm" href="{{ route('admin.savings.accounts.index', ['status' => 'matured']) }}">Matured accounts</a>
                <a class="btn btn-sm" href="{{ route('admin.savings.plans.index') }}">Plans</a>
            </div>
        </div>
        <form class="filters" method="GET" action="{{ route('admin.savings.maturities') }}">
            <select class="select" name="window" onchange="this.form.submit()">
                <option value="7" @selected($window === '7')>Next 7 days</option>
                <option value="30" @selected($window === '30')>Next 30 days</option>
                <option value="90" @selected($window === '90')>Next 90 days</option>
                <option value="all" @selected($window === 'all')>All locked accounts</option>
            </select>
            <select class="select" name="status" onchange="this.form.submit()">
                <option value="">All statuses</option>
                <option value="active" @selected($status === 'active')>Active</option>
                <option value="matured" @selected($status === 'matured')>Matured</option>
            </select>
            <a class="btn btn-muted" href="{{ route('admin.savings.maturities') }}">Reset</a>
        </form>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Account</th>
                        <th>Customer</th>
                        <th>Plan</th>
                        <th class="num">Principal</th>
                        <th class="num">Rate</th>
                        <th class="num">Projected interest</th>
                        <th>Matures</th>
                        <th>Status</th>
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
                                <div class="cell-sub">{{ $account->term_days }} {{ $account->term_days === 1 ? 'day' : 'days' }}</div>
                            </td>
                            <td class="num">{{ number_format($account->principal) }}</td>
                            <td class="num">{{ rtrim(rtrim(number_format($account->interest_bps / 100, 2), '0'), '.') }}%</td>
                            <td class="num">{{ number_format($account->projectedMaturityInterest()) }}</td>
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
                            <td colspan="8" class="empty">No locked savings match this window.</td>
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
