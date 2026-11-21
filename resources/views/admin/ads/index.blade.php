@extends('admin.layouts.app')

@section('title', 'Advertise')
@section('heading', 'Advertise')
@section('subheading', 'Self-serve ad campaigns funded from advertiser wallets')

@section('content')
    @php($currency = config('atutu.wallet.currency', 'ATT'))

    @include('admin.ads.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-amber">
            <span class="stat-label">Awaiting review</span>
            <span class="stat-value">{{ number_format($stats['pending']) }}</span>
            <span class="stat-hint">Approve or reject creative</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Active campaigns</span>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <span class="stat-hint">Delivering right now</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Paused</span>
            <span class="stat-value">{{ number_format($stats['paused']) }}</span>
            <span class="stat-hint">On hold until resumed</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Completed</span>
            <span class="stat-value">{{ number_format($stats['completed']) }}</span>
            <span class="stat-hint">Budget spent or schedule ended</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Cancelled</span>
            <span class="stat-value">{{ number_format($stats['cancelled']) }}</span>
            <span class="stat-hint">Unspent budget refunded</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Rejected</span>
            <span class="stat-value">{{ number_format($stats['rejected']) }}</span>
            <span class="stat-hint">Creative refused, budget refunded</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Budget booked</span>
            <span class="stat-value">{{ number_format($stats['budget']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($currency) }} prepaid by advertisers</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Spent</span>
            <span class="stat-value">{{ number_format($stats['spent']) }}</span>
            <span class="stat-hint">Billed from delivered impressions</span>
        </div>
        <div class="stat">
            <span class="stat-label">Impressions</span>
            <span class="stat-value">{{ number_format($stats['impressions']) }}</span>
            <span class="stat-hint">{{ number_format($stats['reach']) }} unique viewers</span>
        </div>
        <div class="stat">
            <span class="stat-label">Clicks</span>
            <span class="stat-value">{{ number_format($stats['clicks']) }}</span>
            <span class="stat-hint">{{ number_format($stats['ctr'], 2) }}% click-through</span>
        </div>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Impressions per day</h2>
                <a class="btn btn-sm" href="{{ route('admin.ads.export', request()->query()) }}">Export CSV</a>
            </div>
            <div class="panel-body">
                @include('admin.partials.chart', ['series' => $series, 'label' => 'Impressions'])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Clicks per day</h2>
            </div>
            <div class="panel-body">
                @include('admin.partials.chart', ['series' => $clicksSeries, 'label' => 'Clicks'])
            </div>
        </section>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Spend per day</h2>
            </div>
            <div class="panel-body">
                @include('admin.partials.chart', ['series' => $spendSeries, 'label' => 'Spend ('.$currency.')'])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Top advertisers by spend</h2>
            </div>
            @include('admin.partials.bar-list', ['items' => $topAdvertisers])
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Latest campaigns</h2>
            <a class="btn btn-sm" href="{{ route('admin.ads.campaigns') }}">View all</a>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Campaign</th>
                        <th>Advertiser</th>
                        <th>Placement</th>
                        <th class="num">Budget · spent</th>
                        <th class="num">Performance</th>
                        <th>Status</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($latestCampaigns as $campaign)
                        @php($badge = match ($campaign->status) {
                            'active' => 'is-green',
                            'pending' => 'is-amber',
                            'paused' => 'is-violet',
                            'completed' => 'is-blue',
                            'rejected' => 'is-red',
                            default => 'is-gray',
                        })
                        <tr>
                            <td>
                                <div class="cell-main">
                                    <a href="{{ route('admin.ads.show', $campaign) }}">{{ $campaign->headline }}</a>
                                </div>
                                <div class="cell-sub mono">#{{ $campaign->id }}</div>
                            </td>
                            <td>
                                @if ($campaign->user)
                                    <a href="{{ route('admin.users.show', $campaign->user) }}">{{ $campaign->user->displayName() }}</a>
                                @else
                                    Deleted member
                                @endif
                            </td>
                            <td class="cell-sub">
                                {{ \Illuminate\Support\Str::headline($campaign->slot) }}
                                <div class="mono">{{ $campaign->size }}</div>
                            </td>
                            <td class="num">
                                {{ number_format($campaign->budget) }}
                                <div class="cell-sub">{{ number_format($campaign->spent) }} spent</div>
                            </td>
                            <td class="num">
                                {{ number_format($campaign->impressions_count) }}
                                <div class="cell-sub">{{ number_format($campaign->clicks_count) }} clicks</div>
                            </td>
                            <td>
                                <span class="badge {{ $badge }}">
                                    {{ $campaign->status === 'pending' ? 'Awaiting review' : ucfirst($campaign->status) }}
                                </span>
                            </td>
                            <td>
                                <a class="btn btn-sm" href="{{ route('admin.ads.show', $campaign) }}">View</a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No campaigns yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
