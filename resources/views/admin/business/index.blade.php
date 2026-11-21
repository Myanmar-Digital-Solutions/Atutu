@extends('admin.layouts.app')

@section('title', 'Business accounts')
@section('heading', 'Business accounts')
@section('subheading', 'Plans, add-ons, subscribers, renewals and broadcasts')

@section('content')
    @include('admin.business.partials.tabs')

    @php($currency = $stats['currency'])

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">Revenue</span>
            <span class="stat-value">{{ number_format($stats['revenue']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($currency) }} lifetime · {{ number_format($stats['revenue_30d']) }} last 30 days</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Active plans</span>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <span class="stat-hint">{{ number_format($stats['auto_renew']) }} on auto-renew</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Expiring soon</span>
            <span class="stat-value">{{ number_format($stats['expiring']) }}</span>
            <span class="stat-hint">Within 7 days</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Cancelled</span>
            <span class="stat-value">{{ number_format($stats['cancelled']) }}</span>
            <span class="stat-hint">{{ number_format($stats['expired']) }} expired all-time</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Add-ons active</span>
            <span class="stat-value">{{ number_format($stats['addon_purchases']) }}</span>
            <span class="stat-hint">{{ number_format($stats['active_addons']) }} of {{ number_format($stats['addons']) }} add-ons on sale</span>
        </div>
        <div class="stat">
            <span class="stat-label">Broadcasts</span>
            <span class="stat-value">{{ number_format($stats['broadcasts_sent']) }}</span>
            <span class="stat-hint">Sent this month · {{ number_format($stats['broadcasts_scheduled']) }} scheduled</span>
        </div>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Business revenue per day</h2>
                <span class="badge is-gray">{{ \App\Modules\Wallet\Support\Money::label($currency) }}</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.chart', ['series' => $series, 'label' => 'Business revenue ('.$currency.')'])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Active subscriptions by plan</h2>
                <span class="badge is-gray">{{ number_format($stats['active_plans']) }} live plans</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.chart', [
                    'series' => collect($segments)->map(fn ($value, $label) => ['label' => $label, 'value' => $value])->values()->all(),
                    'label' => 'Active subscriptions',
                ])
            </div>
        </section>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Expiring within 7 days</h2>
                <a class="btn btn-sm" href="{{ route('admin.business.subscribers.index', ['status' => 'expiring']) }}">Review</a>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Vendor</th>
                            <th>Plan</th>
                            <th class="num">Ends</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($expiringSubscribers as $subscription)
                            <tr>
                                <td>
                                    <div class="cell-main">{{ $subscription->vendor?->name ?? 'Vendor #'.$subscription->vendor_id }}</div>
                                    <div class="cell-sub">{{ $subscription->user?->displayName() }}</div>
                                </td>
                                <td>{{ $subscription->plan?->name ?? '—' }}</td>
                                <td class="num">
                                    {{ $subscription->ends_at?->format('M j, Y') ?? '—' }}
                                    <div class="cell-sub">{{ $subscription->daysRemaining() }} days left</div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="3" class="empty">Nothing expires this week.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Newest subscriptions</h2>
                <a class="btn btn-sm" href="{{ route('admin.business.subscribers.index') }}">All subscribers</a>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Vendor</th>
                            <th>Plan</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($latestSubscribers as $subscription)
                            <tr>
                                <td>
                                    <div class="cell-main">{{ $subscription->vendor?->name ?? 'Vendor #'.$subscription->vendor_id }}</div>
                                    <div class="cell-sub">{{ $subscription->created_at?->diffForHumans() }}</div>
                                </td>
                                <td>{{ $subscription->plan?->name ?? '—' }}</td>
                                <td>
                                    <span class="badge {{ $subscription->status === 'active' ? 'is-green' : 'is-gray' }}">
                                        {{ ucfirst($subscription->status) }}
                                    </span>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="3" class="empty">No subscriptions yet.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>
@endsection
