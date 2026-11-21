@extends('admin.layouts.app')

@section('title', 'Membership renewals')
@section('heading', 'Memberships')
@section('subheading', 'Memberships ending soon, value at risk and scheduled cancellations')

@section('content')
    @include('admin.memberships.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-amber">
            <span class="stat-label">Expiring ≤ 7 days</span>
            <span class="stat-value">{{ number_format($stats['expiring_7d']) }}</span>
            <span class="stat-hint">Renewal opportunities</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Expiring ≤ 30 days</span>
            <span class="stat-value">{{ number_format($stats['expiring_30d']) }}</span>
            <span class="stat-hint">Upcoming renewals</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Ending today</span>
            <span class="stat-value">{{ number_format($stats['ending_today']) }}</span>
            <span class="stat-hint">Last paid day</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Value at risk</span>
            <span class="stat-value">{{ number_format($stats['value_at_risk']) }}</span>
            <span class="stat-hint">Paid value ending in {{ $window }} days</span>
        </div>
        <div class="stat">
            <span class="stat-label">Set to cancel</span>
            <span class="stat-value">{{ number_format($stats['cancelled']) }}</span>
            <span class="stat-hint">End after paid period</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.memberships.renewals') }}">
                <select class="select" name="window" onchange="this.form.submit()">
                    <option value="7" @selected($window === 7)>Ending in 7 days</option>
                    <option value="14" @selected($window === 14)>Ending in 14 days</option>
                    <option value="30" @selected($window === 30)>Ending in 30 days</option>
                    <option value="60" @selected($window === 60)>Ending in 60 days</option>
                </select>
                <select class="select" name="plan" onchange="this.form.submit()">
                    <option value="0">All plans</option>
                    @foreach ($plans as $plan)
                        <option value="{{ $plan->id }}" @selected($planFilter === $plan->id)>{{ $plan->name }}</option>
                    @endforeach
                </select>
                @if ($planFilter > 0)
                    <a class="btn btn-muted" href="{{ route('admin.memberships.renewals', ['window' => $window]) }}">Reset</a>
                @endif
            </form>
            <a class="btn" href="{{ route('admin.memberships.renewals.export', request()->query()) }}">Export CSV</a>
            <a class="btn" href="{{ route('admin.payments.transactions', ['q' => 'Membership']) }}">Renewal history</a>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Member</th>
                        <th>Plan</th>
                        <th class="num">Paid</th>
                        <th>Ends</th>
                        <th class="num">Days left</th>
                        <th>Note</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($subscriptions as $subscription)
                        @php
                            $daysLeft = max(0, (int) ceil(now()->diffInDays($subscription->ends_at, false)));
                        @endphp
                        <tr>
                            <td>
                                <div class="cell-main">
                                    @if ($subscription->user)
                                        <a href="{{ route('admin.users.show', $subscription->user_id) }}">{{ $subscription->user->displayName() }}</a>
                                    @else
                                        Deleted member
                                    @endif
                                </div>
                                <div class="cell-sub mono">sub #{{ $subscription->id }}</div>
                            </td>
                            <td>
                                <div class="cell-main">
                                    @if ($subscription->plan)
                                        <a href="{{ route('admin.memberships.show', $subscription->plan) }}">{{ $subscription->plan->name }}</a>
                                    @else
                                        Removed plan
                                    @endif
                                </div>
                                <div class="cell-sub">{{ ucfirst($subscription->billing_cycle ?? 'monthly') }}</div>
                            </td>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format($subscription->price_paid, $subscription->currency) }}</td>
                            <td class="cell-sub">
                                {{ $subscription->ends_at?->format('M j, Y') ?? '—' }}
                                @if ($subscription->isInGrace())
                                    <div class="cell-sub">Grace until {{ $subscription->grace_ends_at?->format('M j, Y') }}</div>
                                @endif
                                @if ($subscription->is_trial && $subscription->trial_ends_at)
                                    <div class="cell-sub">Trial ends {{ $subscription->trial_ends_at->format('M j, Y') }}</div>
                                @endif
                            </td>
                            <td class="num">
                                @if ($daysLeft <= 7)
                                    <span class="badge is-amber">{{ $daysLeft }} days</span>
                                @else
                                    {{ number_format($daysLeft) }}
                                @endif
                            </td>
                            <td class="cell-sub">
                                @if ($subscription->auto_renew)
                                    <span class="badge is-green tiny">Auto-renew on</span>
                                @else
                                    <span class="badge is-gray tiny">Auto-renew off</span>
                                @endif
                                @if ((int) $subscription->renewal_failures > 0)
                                    <span class="badge is-red tiny">{{ $subscription->renewal_failures }} failed</span>
                                @endif
                                <div class="cell-sub">{{ $subscription->isCancelled() ? 'Cancels after this period' : 'Due for renewal' }}</div>
                            </td>
                            <td>
                                @if (! $subscription->isCancelled())
                                    <form method="POST" action="{{ route('admin.memberships.subscriptions.cancel', $subscription) }}" onsubmit="return confirm('End this membership after its paid period?');">
                                        @csrf
                                        <button class="btn btn-sm btn-danger" type="submit">Cancel</button>
                                    </form>
                                @else
                                    <span class="cell-sub">—</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No memberships end in the selected window.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $subscriptions])
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Scheduled cancellations</h2>
            <a class="btn btn-sm" href="{{ route('admin.memberships.subscribers', ['status' => 'cancelled']) }}">All cancellations</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Member</th>
                        <th>Plan</th>
                        <th class="num">Paid</th>
                        <th>Ends</th>
                        <th class="num">Days left</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($cancelling as $subscription)
                        @php
                            $daysLeft = max(0, (int) ceil(now()->diffInDays($subscription->ends_at ?? now(), false)));
                        @endphp
                        <tr>
                            <td>
                                <div class="cell-main">
                                    @if ($subscription->user)
                                        <a href="{{ route('admin.users.show', $subscription->user_id) }}">{{ $subscription->user->displayName() }}</a>
                                    @else
                                        Deleted member
                                    @endif
                                </div>
                                <div class="cell-sub mono">sub #{{ $subscription->id }}</div>
                            </td>
                            <td>{{ $subscription->plan?->name ?? 'Removed plan' }}</td>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format($subscription->price_paid, $subscription->currency) }}</td>
                            <td class="cell-sub">{{ $subscription->ends_at?->format('M j, Y') ?? '—' }}</td>
                            <td class="num">{{ number_format($daysLeft) }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="empty">No scheduled cancellations.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
