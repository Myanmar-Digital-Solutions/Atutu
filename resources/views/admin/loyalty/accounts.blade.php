@extends('admin.layouts.app')

@section('title', 'Loyalty accounts')
@section('heading', 'Loyalty')
@section('subheading', 'Customer point balances, lifetime value and manual adjustments')

@section('content')
    @include('admin.loyalty.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Loyalty accounts</span>
            <span class="stat-value">{{ number_format($stats['linked']) }}</span>
            <span class="stat-hint">Linked customer records</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Members with points</span>
            <span class="stat-value">{{ number_format($stats['holders']) }}</span>
            <span class="stat-hint">Positive balances</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Points outstanding</span>
            <span class="stat-value">{{ number_format($stats['outstanding']) }}</span>
            <span class="stat-hint">Redeemable balance</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Average balance</span>
            <span class="stat-value">{{ number_format($stats['avg']) }}</span>
            <span class="stat-hint">Across all accounts</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.loyalty.accounts') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search name or member id">
                <input class="input" type="number" name="min_balance" value="{{ $minBalance > 0 ? $minBalance : '' }}" min="0" placeholder="Min balance">
                <select class="select" name="sort" onchange="this.form.submit()">
                    <option value="balance" @selected($sort === 'balance')>Highest balance</option>
                    <option value="lifetime" @selected($sort === 'lifetime')>Most lifetime points</option>
                    <option value="spend" @selected($sort === 'spend')>Highest lifetime spend</option>
                    <option value="newest" @selected($sort === 'newest')>Newest accounts</option>
                    <option value="oldest" @selected($sort === 'oldest')>Oldest accounts</option>
                </select>
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $minBalance > 0)
                    <a class="btn btn-muted" href="{{ route('admin.loyalty.accounts') }}">Reset</a>
                @endif
            </form>
            <div style="display:flex;gap:8px;align-items:center;">
                <span class="badge is-gray">{{ number_format($accounts->total()) }} accounts</span>
                <a class="btn" href="{{ route('admin.loyalty.export', request()->query()) }}">Export CSV</a>
            </div>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Customer</th>
                        <th class="num">Balance</th>
                        <th class="num">Lifetime points</th>
                        <th class="num">Lifetime spend</th>
                        <th>Adjust points</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($accounts as $account)
                        <tr>
                            <td>
                                <div class="cell-main">
                                    @if ($account->user)
                                        <a href="{{ route('admin.loyalty.show', $account->user) }}">{{ $account->user->displayName() }}</a>
                                    @else
                                        Deleted member
                                    @endif
                                </div>
                                <div class="cell-sub mono">#{{ $account->user_id }}</div>
                            </td>
                            <td class="num">{{ number_format($account->points_balance) }}</td>
                            <td class="num">{{ number_format($account->lifetime_points) }}</td>
                            <td class="num">{{ number_format($account->lifetime_spend) }}</td>
                            <td>
                                <form class="filters" method="POST" action="{{ route('admin.loyalty.adjust', $account->user_id) }}">
                                    @csrf
                                    <input class="input" type="number" name="points" placeholder="+50 or -20" required style="width:110px;">
                                    <input class="input" type="text" name="note" placeholder="Reason" maxlength="255" style="width:160px;">
                                    <button class="btn btn-sm btn-primary" type="submit">Apply</button>
                                    <a class="btn btn-sm" href="{{ route('admin.loyalty.show', $account->user) }}">History</a>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="empty">No loyalty accounts match these filters.</td>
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
