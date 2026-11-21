@extends('admin.layouts.app')

@section('title', 'Membership reports')
@section('heading', 'Memberships')
@section('subheading', 'Growth, churn and revenue by plan for the selected window')

@section('content')
    @include('admin.memberships.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">New subscriptions</span>
            <span class="stat-value">{{ number_format($stats['new']) }}</span>
            <span class="stat-hint">Started in this window</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Revenue</span>
            <span class="stat-value">{{ number_format($stats['revenue']) }}</span>
            <span class="stat-hint">Paid in this window</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Average paid</span>
            <span class="stat-value">{{ number_format($stats['avg']) }}</span>
            <span class="stat-hint">Per new subscription</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Cancellations</span>
            <span class="stat-value">{{ number_format($stats['cancelled']) }}</span>
            <span class="stat-hint">{{ number_format($stats['churn']) }}% of new sign-ups</span>
        </div>
        <div class="stat">
            <span class="stat-label">Current members</span>
            <span class="stat-value">{{ number_format($stats['members']) }}</span>
            <span class="stat-hint">Paid and in period</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Expiring ≤ 30 days</span>
            <span class="stat-value">{{ number_format($stats['expiring_30d']) }}</span>
            <span class="stat-hint">Upcoming renewals</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.memberships.reports') }}">
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Apply</button>
                @if (request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route('admin.memberships.reports') }}">Reset</a>
                @endif
            </form>
            <a class="btn" href="{{ route('admin.memberships.reports.export', request()->query()) }}">Export CSV</a>
        </div>
        <div class="panel-body">
            @include('admin.partials.chart', ['series' => $series, 'label' => 'New subscriptions'])
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Revenue in window</h2>
        </div>
        <div class="panel-body">
            @include('admin.partials.chart', ['series' => $revenueSeries, 'label' => 'Membership revenue'])
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Plan breakdown</h2>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Plan</th>
                        <th class="num">New subscriptions</th>
                        <th class="num">Revenue</th>
                        <th class="num">Average paid</th>
                        <th class="num">Current members</th>
                        <th class="num">Share</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($perPlan as $plan)
                        @php
                            $avgPaid = $plan->range_subscriptions_count > 0
                                ? (int) round((int) $plan->range_revenue / $plan->range_subscriptions_count)
                                : 0;
                        @endphp
                        <tr>
                            <td>
                                <div class="cell-main"><a href="{{ route('admin.memberships.show', $plan) }}">{{ $plan->name }}</a></div>
                                <div class="cell-sub mono">{{ $plan->slug }}</div>
                            </td>
                            <td class="num">{{ number_format($plan->range_subscriptions_count) }}</td>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format((int) $plan->range_revenue, $plan->currency) }}</td>
                            <td class="num">{{ number_format($avgPaid) }}</td>
                            <td class="num">{{ number_format($plan->current_subscriptions_count) }}</td>
                            <td class="num">
                                {{ $totalRangeRevenue > 0 ? number_format((int) $plan->range_revenue / $totalRangeRevenue * 100, 1) : '0.0' }}%
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No plans yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
