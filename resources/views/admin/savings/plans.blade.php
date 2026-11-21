@extends('admin.layouts.app')

@section('title', 'Savings plans')
@section('heading', 'Savings')
@section('subheading', 'Rates, limits and performance for every savings product')

@section('content')
    @include('admin.savings.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Plans</span>
            <span class="stat-value">{{ number_format($stats['plans']) }}</span>
            <span class="stat-hint">Savings products configured</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Active</span>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <span class="stat-hint">Visible to customers</span>
        </div>
        <div class="stat">
            <span class="stat-label">Accounts</span>
            <span class="stat-value">{{ number_format($stats['accounts']) }}</span>
            <span class="stat-hint">Opened across all plans</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Principal held</span>
            <span class="stat-value">{{ number_format($stats['principal']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label(config('atutu.wallet.currency', 'ATT')) }} across open accounts</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Plan catalogue</h2>
            <span class="badge is-gray">Rate changes only apply to new accounts</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Plan</th>
                        <th>Type</th>
                        <th>Term</th>
                        <th class="num">Rate</th>
                        <th class="num">Minimum</th>
                        <th class="num">Maximum</th>
                        <th class="num">Accounts</th>
                        <th class="num">Principal</th>
                        <th class="num">Accrued</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($plans as $plan)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $plan->name }}</div>
                                <div class="cell-sub mono">{{ $plan->code }}</div>
                            </td>
                            <td>{{ ucfirst($plan->type) }}</td>
                            <td>{{ $plan->term_days > 0 ? $plan->term_days.' '.($plan->term_days === 1 ? 'day' : 'days') : 'No lock' }}</td>
                            <td class="num">
                                <strong>{{ rtrim(rtrim(number_format($plan->interest_bps / 100, 2), '0'), '.') }}%</strong>
                                <div class="cell-sub">{{ $plan->interest_basis === 'annual' ? 'per year' : 'per term' }}</div>
                            </td>
                            <td class="num">{{ number_format($plan->min_amount) }}</td>
                            <td class="num">{{ $plan->max_amount !== null ? number_format($plan->max_amount) : '—' }}</td>
                            <td class="num">{{ number_format($plan->accounts_count) }}</td>
                            <td class="num">{{ number_format((int) ($plan->principal_held ?? 0)) }}</td>
                            <td class="num">{{ number_format((int) ($plan->interest_held ?? 0)) }}</td>
                            <td>
                                <span class="badge {{ $plan->is_active ? 'is-green' : 'is-gray' }}">
                                    {{ $plan->is_active ? 'Active' : 'Hidden' }}
                                </span>
                            </td>
                            <td>
                                <div style="display:flex;gap:8px;">
                                    <a class="btn btn-sm" href="{{ route('admin.savings.edit', $plan) }}">Edit</a>
                                    <form method="POST" action="{{ route('admin.savings.toggle', $plan) }}">
                                        @csrf
                                        <button class="btn btn-sm btn-muted" type="submit">
                                            {{ $plan->is_active ? 'Hide' : 'Show' }}
                                        </button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="11" class="empty">No savings plans are configured.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
