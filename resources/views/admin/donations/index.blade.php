@extends('admin.layouts.app')

@section('title', 'Donations')
@section('heading', 'Donations')
@section('subheading', 'Campaigns, donor receipts, refunds and recurring giving')

@section('content')
    @php($currency = config('atutu.donations.currency', 'MMK'))

    @include('admin.donations.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">Raised</span>
            <span class="stat-value">{{ number_format($stats['raised']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($currency) }} from completed donations</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Donations</span>
            <span class="stat-value">{{ number_format($stats['donations']) }}</span>
            <span class="stat-hint">Avg {{ \App\Modules\Wallet\Support\Money::format($stats['average'], $currency) }}</span>
        </div>
        <div class="stat">
            <span class="stat-label">Donors</span>
            <span class="stat-value">{{ number_format($stats['donors']) }}</span>
            <span class="stat-hint">Unique supporters</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Recurring active</span>
            <span class="stat-value">{{ number_format($stats['recurring_active']) }}</span>
            <span class="stat-hint">{{ number_format($stats['recurring_paused']) }} paused</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Active campaigns</span>
            <span class="stat-value">{{ number_format($stats['active_campaigns']) }}</span>
            <span class="stat-hint">of {{ number_format($stats['campaigns']) }} total · {{ number_format($stats['paused_campaigns']) }} paused</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Goals reached</span>
            <span class="stat-value">{{ number_format($stats['goal_reached']) }}</span>
            <span class="stat-hint">Campaigns at 100%</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Refunded</span>
            <span class="stat-value">{{ number_format($stats['refunded_amount']) }}</span>
            <span class="stat-hint">{{ number_format($stats['refunded_count']) }} donations reversed</span>
        </div>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Donations per day</h2>
                <span class="badge is-gray">{{ \App\Modules\Wallet\Support\Money::label($currency) }}</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.chart', ['series' => $series, 'label' => 'Donations ('.$currency.')'])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Top campaigns by raised amount</h2>
                <a class="btn btn-sm" href="{{ route('admin.donations.campaigns', ['sort' => 'raised']) }}">All campaigns</a>
            </div>
            @include('admin.partials.bar-list', ['items' => $topCampaigns])
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Recent donations</h2>
            <a class="btn btn-sm" href="{{ route('admin.donations.records') }}">View all</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Receipt</th>
                        <th>Donor</th>
                        <th>Campaign</th>
                        <th class="num">Amount</th>
                        <th>Status</th>
                        <th>Received</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($recentDonations as $donation)
                        <tr>
                            <td class="mono">{{ $donation->reference ?? '#'.$donation->id }}</td>
                            <td>
                                <div class="cell-main">{{ $donation->anonymous ? 'Anonymous' : ($donation->user?->displayName() ?? 'Deleted member') }}</div>
                                <div class="cell-sub mono">{{ $donation->user?->phone }}</div>
                            </td>
                            <td>
                                @if ($donation->campaign)
                                    <a href="{{ route('admin.donations.show', $donation->campaign) }}">{{ $donation->campaign->title }}</a>
                                @else
                                    <span class="cell-sub">Deleted campaign</span>
                                @endif
                            </td>
                            <td class="num">{{ number_format((int) $donation->amount) }} <span class="cell-sub">{{ \App\Modules\Wallet\Support\Money::label($donation->currency) }}</span></td>
                            <td>
                                <span class="badge {{ $donation->isRefunded() ? 'is-red' : 'is-green' }}">
                                    {{ ucfirst($donation->status) }}
                                </span>
                            </td>
                            <td class="cell-sub">{{ $donation->created_at?->format('M j, Y H:i') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No donations yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Recent recurring donations</h2>
            <a class="btn btn-sm" href="{{ route('admin.donations.recurring') }}">View all</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Donor</th>
                        <th>Campaign</th>
                        <th class="num">Amount</th>
                        <th>Frequency</th>
                        <th>Status</th>
                        <th>Next run</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($recurringPlans as $plan)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $plan->user?->displayName() ?? 'Deleted member' }}</div>
                                <div class="cell-sub mono">{{ $plan->user?->phone }}</div>
                            </td>
                            <td>
                                @if ($plan->campaign)
                                    <a href="{{ route('admin.donations.show', $plan->campaign) }}">{{ $plan->campaign->title }}</a>
                                @else
                                    <span class="cell-sub">Deleted campaign</span>
                                @endif
                            </td>
                            <td class="num">{{ number_format((int) $plan->amount) }} <span class="cell-sub">{{ \App\Modules\Wallet\Support\Money::label($plan->currency) }}</span></td>
                            <td>{{ ucfirst($plan->frequency) }}</td>
                            <td>
                                <span class="badge {{ $plan->status === 'active' ? 'is-green' : ($plan->status === 'paused' ? 'is-amber' : 'is-gray') }}">
                                    {{ ucfirst($plan->status) }}
                                </span>
                            </td>
                            <td class="cell-sub">{{ $plan->status === 'active' ? $plan->next_run_at?->format('M j, Y') : '—' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No recurring donations yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
