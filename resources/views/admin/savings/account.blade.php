@extends('admin.layouts.app')

@section('title', 'Savings account '.$account->number)
@section('heading', 'Savings')
@section('subheading', $account->number.' · '.($account->user?->displayName() ?? 'Deleted member'))

@section('content')
    @include('admin.savings.partials.tabs')

    <section class="panel">
        <div class="profile">
            <div class="profile-id">
                <div>
                    <div class="profile-name">
                        {{ $account->name }}
                        <span class="badge {{ $account->status === 'active' ? 'is-green' : ($account->status === 'matured' ? 'is-amber' : 'is-gray') }}">
                            {{ ucfirst($account->status) }}
                        </span>
                    </div>
                    <div class="profile-sub mono">{{ $account->number }}</div>
                </div>
            </div>
            <div class="profile-actions">
                <a class="btn" href="{{ route('admin.savings.accounts.index') }}">Back to accounts</a>
                @if ($account->user)
                    <a class="btn" href="{{ route('admin.users.show', $account->user_id) }}">View customer</a>
                @endif
            </div>
        </div>

        <div class="detail-grid">
            <div>
                <div class="detail-label">Customer</div>
                <div class="detail-value">
                    @if ($account->user)
                        <a href="{{ route('admin.users.show', $account->user_id) }}">{{ $account->user->displayName() }}</a>
                    @else
                        Deleted member
                    @endif
                </div>
            </div>
            <div>
                <div class="detail-label">Plan</div>
                <div class="detail-value">{{ $account->plan?->name ?? 'Deleted plan' }}</div>
            </div>
            <div>
                <div class="detail-label">Interest rate</div>
                <div class="detail-value">
                    {{ rtrim(rtrim(number_format($account->interest_bps / 100, 2), '0'), '.') }}%
                    <span class="cell-sub">{{ $account->interest_basis === 'annual' ? 'per year' : 'per term' }}</span>
                </div>
            </div>
            <div>
                <div class="detail-label">Term</div>
                <div class="detail-value">{{ $account->term_days > 0 ? $account->term_days.' '.($account->term_days === 1 ? 'day' : 'days') : 'Flexible' }}</div>
            </div>
            <div>
                <div class="detail-label">Opened</div>
                <div class="detail-value">{{ $account->opened_at?->format('M j, Y H:i') ?? '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Maturity</div>
                <div class="detail-value">{{ $account->maturity_at?->format('M j, Y H:i') ?? 'Flexible' }}</div>
            </div>
            <div>
                <div class="detail-label">Last accrual</div>
                <div class="detail-value">{{ $account->last_accrued_at?->diffForHumans() ?? '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Closed</div>
                <div class="detail-value">{{ $account->closed_at?->format('M j, Y H:i') ?? '—' }}</div>
            </div>
        </div>
    </section>

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Principal</span>
            <span class="stat-value">{{ number_format($summary['principal']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($summary['currency']) }} deposited balance</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Accrued interest</span>
            <span class="stat-value">{{ number_format($summary['interest_accrued']) }}</span>
            <span class="stat-hint">Unpaid and still on account</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Interest paid</span>
            <span class="stat-value">{{ number_format($summary['interest_paid']) }}</span>
            <span class="stat-hint">Lifetime payouts</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Balance</span>
            <span class="stat-value">{{ number_format($summary['balance']) }}</span>
            <span class="stat-hint">{{ number_format($summary['total_deposited']) }} deposited in total</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Account activity</h2>
            <a class="btn btn-sm" href="{{ route('admin.savings.transactions.index', ['q' => $account->number]) }}">All transactions</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Type</th>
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
                            <td class="num"><strong>{{ number_format($transaction->amount) }}</strong></td>
                            <td class="num">{{ number_format($transaction->balance_after) }}</td>
                            <td class="cell-sub">{{ $transaction->description }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="empty">No transactions on this account yet.</td>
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
