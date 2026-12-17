@extends('admin.layouts.app')

@section('title', 'Loyalty · '.$user->displayName())
@section('heading', 'Loyalty')
@section('subheading', $user->displayName().' · Point balance, history and manual adjustments')

@section('content')
    @include('admin.loyalty.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-amber">
            <span class="stat-label">Points balance</span>
            <span class="stat-value">{{ number_format($stats['balance']) }}</span>
            <span class="stat-hint">Available to redeem</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Lifetime points</span>
            <span class="stat-value">{{ number_format($stats['lifetime']) }}</span>
            <span class="stat-hint">Ever awarded</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Earned</span>
            <span class="stat-value">{{ number_format($stats['earned']) }}</span>
            <span class="stat-hint">Positive ledger entries</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Redeemed</span>
            <span class="stat-value">{{ number_format($stats['spent']) }}</span>
            <span class="stat-hint">Used on orders</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Ledger entries</span>
            <span class="stat-value">{{ number_format($stats['entries']) }}</span>
            <span class="stat-hint">All point movements</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Tier</span>
            <span class="stat-value">{{ $tier['tier']['name'] }}</span>
            <span class="stat-hint">
                ×{{ rtrim(rtrim(number_format($tier['tier']['multiplier'], 2), '0'), '.') }} earn
                @if ($tier['next_tier'])
                    · {{ number_format($tier['spend_to_next']) }} to {{ $tier['next_tier']['name'] }}
                @else
                    · top tier
                @endif
            </span>
        </div>
        <div class="stat">
            <span class="stat-label">Lifetime spend</span>
            <span class="stat-value">{{ number_format($stats['spend']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label(config('atutu.wallet.currency', 'ATT')) }} across supported sources</span>
        </div>
        <div class="stat">
            <span class="stat-label">Account opened</span>
            <span class="stat-value">{{ $account?->created_at?->format('M j, Y') ?? '—' }}</span>
            <span class="stat-hint">{{ $account ? 'Loyalty account active' : 'No account record' }}</span>
        </div>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="profile">
                <div class="profile-id">
                    <div>
                        <div class="profile-name">{{ $user->displayName() }}</div>
                        <div class="profile-sub mono">{{ $user->phone }}</div>
                    </div>
                </div>
                <div class="profile-actions">
                    <a class="btn" href="{{ route('admin.users.show', $user) }}">View member</a>
                    <a class="btn" href="{{ route('admin.loyalty.accounts') }}">Back to accounts</a>
                </div>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Adjust points</h2>
            </div>
            <form method="POST" action="{{ route('admin.loyalty.adjust', $user) }}" onsubmit="return confirm('Apply this point adjustment?');">
                @csrf
                @if ($errors->any())
                    <div class="panel-body"><div class="error-box">{{ $errors->first() }}</div></div>
                @endif
                <div class="form-grid">
                    <div class="field">
                        <label for="points">Points (+ earn / − spend)</label>
                        <input class="input" id="points" type="number" name="points" min="-1000000" max="1000000" required>
                    </div>
                    <div class="field">
                        <label for="note">Note</label>
                        <input class="input" id="note" type="text" name="note" maxlength="255" placeholder="Goodwill bonus">
                    </div>
                </div>
                <div class="form-actions">
                    <button class="btn btn-primary" type="submit">Apply adjustment</button>
                </div>
            </form>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.loyalty.show', $user) }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search note">
                <select class="select" name="reason" onchange="this.form.submit()">
                    <option value="all" @selected($reason === 'all')>All reasons</option>
                    @foreach ($reasons as $option)
                        <option value="{{ $option }}" @selected($reason === $option)>{{ ucfirst($option) }}</option>
                    @endforeach
                </select>
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $reason !== 'all' || request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route('admin.loyalty.show', $user) }}">Reset</a>
                @endif
            </form>
            <span class="badge is-gray">{{ number_format($transactions->total()) }} entries</span>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Entry</th>
                        <th class="num">Points</th>
                        <th class="num">Balance after</th>
                        <th>Reason</th>
                        <th>Order</th>
                        <th>Date</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($transactions as $transaction)
                        <tr data-record="{{ route('admin.records.show', ['loyalty-transaction', $transaction->id]) }}">
                            <td class="cell-main">#{{ $transaction->id }}</td>
                            <td class="num">
                                <span class="badge {{ $transaction->points >= 0 ? 'is-green' : 'is-red' }}">
                                    {{ $transaction->points >= 0 ? '+' : '−' }}{{ number_format(abs($transaction->points)) }}
                                </span>
                            </td>
                            <td class="num">{{ number_format($transaction->balance_after) }}</td>
                            <td class="cell-sub">
                                {{ ucfirst($transaction->reason) }}
                                @if ($transaction->note)
                                    <div style="margin-top: 1px;">{{ $transaction->note }}</div>
                                @endif
                            </td>
                            <td class="cell-sub">
                                @if ($transaction->order)
                                    <a href="{{ route('admin.shop.orders.show', $transaction->order) }}">{{ $transaction->order->number }}</a>
                                @else
                                    —
                                @endif
                            </td>
                            <td class="cell-sub">{{ $transaction->created_at?->format('M j, Y H:i') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No points activity for this customer yet.</td>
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
