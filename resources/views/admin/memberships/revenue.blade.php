@extends('admin.layouts.app')

@section('title', 'Membership revenue')
@section('heading', 'Memberships')
@section('subheading', 'Payments by plan and billing cycle')

@section('content')
    @include('admin.memberships.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-violet">
            <span class="stat-label">Lifetime revenue</span>
            <span class="stat-value">{{ number_format($stats['revenue']) }}</span>
            <span class="stat-hint">All membership payments</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Est. MRR</span>
            <span class="stat-value">{{ number_format($stats['mrr']) }}</span>
            <span class="stat-hint">Monthly recurring value</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Paying members</span>
            <span class="stat-value">{{ number_format($stats['members']) }}</span>
            <span class="stat-hint">Paid and in period</span>
        </div>
        <div class="stat">
            <span class="stat-label">Average paid</span>
            <span class="stat-value">{{ number_format($stats['avg']) }}</span>
            <span class="stat-hint">Per subscription</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Yearly share</span>
            <span class="stat-value">{{ number_format($stats['yearly_share']) }}%</span>
            <span class="stat-hint">Revenue from yearly billing</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Revenue trend</h2>
            <a class="btn btn-sm" href="{{ route('admin.memberships.revenue.export') }}">Export CSV</a>
        </div>
        <div class="panel-body">
            @include('admin.partials.chart', ['series' => $series, 'label' => 'Membership revenue'])
        </div>
    </section>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Revenue by plan</h2>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $planRevenue])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Revenue by billing cycle</h2>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $cycleRevenue])
            </div>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Plan performance</h2>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Plan</th>
                        <th class="num">Current members</th>
                        <th class="num">Subscriptions</th>
                        <th class="num">Revenue</th>
                        <th class="num">Share</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($perPlan as $plan)
                        <tr>
                            <td>
                                <div class="cell-main"><a href="{{ route('admin.memberships.show', $plan) }}">{{ $plan->name }}</a></div>
                                <div class="cell-sub mono">{{ $plan->slug }}</div>
                            </td>
                            <td class="num">{{ number_format($plan->current_subscriptions_count) }}</td>
                            <td class="num">{{ number_format($plan->total_subscriptions_count) }}</td>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format((int) $plan->revenue_total, $plan->currency) }}</td>
                            <td class="num">
                                {{ $revenueTotal > 0 ? number_format((int) $plan->revenue_total / $revenueTotal * 100, 1) : '0.0' }}%
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="empty">No membership revenue yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
