@extends('admin.layouts.app')

@section('title', 'Memberships')
@section('heading', 'Memberships')
@section('subheading', 'Plan performance, members and revenue at a glance')

@section('content')
    @include('admin.memberships.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Plans</span>
            <span class="stat-value">{{ number_format($stats['plans']) }}</span>
            <span class="stat-hint">{{ number_format($stats['active_plans']) }} active</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Current members</span>
            <span class="stat-value">{{ number_format($stats['members']) }}</span>
            <span class="stat-hint">Paid and in period</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Est. MRR</span>
            <span class="stat-value">{{ number_format($stats['mrr']) }}</span>
            <span class="stat-hint">Monthly recurring value</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Lifetime revenue</span>
            <span class="stat-value">{{ number_format($stats['revenue']) }}</span>
            <span class="stat-hint">All membership payments</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Expiring ≤ 7 days</span>
            <span class="stat-value">{{ number_format($expiringSoon) }}</span>
            <span class="stat-hint">Renewal opportunities</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Set to cancel</span>
            <span class="stat-value">{{ number_format($stats['cancelled']) }}</span>
            <span class="stat-hint">{{ number_format($stats['expired']) }} already expired</span>
        </div>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">New subscriptions</h2>
                <a class="btn btn-sm" href="{{ route('admin.memberships.reports') }}">Reports</a>
            </div>
            <div class="panel-body">
                @include('admin.partials.chart', ['series' => $series, 'label' => 'Subscriptions'])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Revenue trend</h2>
                <a class="btn btn-sm" href="{{ route('admin.memberships.revenue') }}">Revenue</a>
            </div>
            <div class="panel-body">
                @include('admin.partials.chart', ['series' => $revenueSeries, 'label' => 'Membership revenue'])
            </div>
        </section>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Members by plan</h2>
                <a class="btn btn-sm" href="{{ route('admin.memberships.plans') }}">All plans</a>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $planBreakdown])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Top plans</h2>
                <a class="btn btn-sm" href="{{ route('admin.memberships.create') }}">New plan</a>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Plan</th>
                            <th class="num">Members</th>
                            <th class="num">Monthly</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($topPlans as $plan)
                            <tr>
                                <td>
                                    <div class="cell-main">
                                        <a href="{{ route('admin.memberships.show', $plan) }}">{{ $plan->name }}</a>
                                        @if ($plan->isFeatured())
                                            <span class="badge is-violet tiny">Featured</span>
                                        @endif
                                    </div>
                                    <div class="cell-sub mono">{{ $plan->slug }}</div>
                                </td>
                                <td class="num">{{ number_format($plan->current_subscriptions_count) }}</td>
                                <td class="num">{{ \App\Modules\Wallet\Support\Money::format($plan->monthlyPrice(), $plan->currency) }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="3" class="empty">No membership plans yet.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Recent subscribers</h2>
            <a class="btn btn-sm" href="{{ route('admin.memberships.subscribers') }}">All subscribers</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Member</th>
                        <th>Plan</th>
                        <th class="num">Paid</th>
                        <th>Period</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($recentSubscriptions as $subscription)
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
                                {{ $subscription->starts_at?->format('M j, Y') ?? '—' }}
                                →
                                {{ $subscription->ends_at?->format('M j, Y') ?? '—' }}
                            </td>
                            <td>
                                <span class="badge {{ $subscription->isCurrent() ? 'is-green' : ($subscription->status === 'expired' ? 'is-gray' : 'is-amber') }}">
                                    {{ ucfirst($subscription->status) }}
                                </span>
                                @if ($subscription->is_trial)
                                    <span class="badge is-amber tiny">Trial</span>
                                @endif
                                @if ($subscription->is_comped)
                                    <span class="badge is-blue tiny">Comped</span>
                                @endif
                                @if ($subscription->isInGrace())
                                    <span class="badge is-amber tiny">Grace</span>
                                @endif
                                @if ($subscription->isRefunded())
                                    <span class="badge is-red tiny">Refunded</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="empty">No subscriptions yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
