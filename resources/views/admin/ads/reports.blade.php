@extends('admin.layouts.app')

@section('title', 'Advertise · Reports')
@section('heading', 'Advertise')
@section('subheading', 'Delivery, engagement and spend for the selected window')

@section('content')
    @php($currency = config('atutu.wallet.currency', 'ATT'))

    @include('admin.ads.partials.tabs')

    <section class="panel">
        <div class="panel-body">
            <form class="filters" method="GET" action="{{ route('admin.ads.reports') }}">
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Apply</button>
                <a class="btn btn-muted" href="{{ route('admin.ads.reports') }}">Last 30 days</a>
                <span class="cell-sub">{{ $from->format('M j, Y') }} – {{ $to->format('M j, Y') }}</span>
            </form>
        </div>
    </section>

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Impressions</span>
            <span class="stat-value">{{ number_format($stats['impressions']) }}</span>
            <span class="stat-hint">Served in this window</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Reach</span>
            <span class="stat-value">{{ number_format($stats['reach']) }}</span>
            <span class="stat-hint">Newly reached viewers</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Clicks</span>
            <span class="stat-value">{{ number_format($stats['clicks']) }}</span>
            <span class="stat-hint">{{ number_format($stats['ctr'], 2) }}% click-through</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Spend</span>
            <span class="stat-value">{{ number_format($stats['spend']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($currency) }} billed from delivery</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Active campaigns</span>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <span class="stat-hint">Delivering right now</span>
        </div>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Impressions per day</h2>
            </div>
            <div class="panel-body">
                @include('admin.partials.chart', ['series' => $impressionsSeries, 'label' => 'Impressions'])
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

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Spend per day</h2>
            <span class="badge is-gray">{{ \App\Modules\Wallet\Support\Money::label($currency) }}</span>
        </div>
        <div class="panel-body">
            @include('admin.partials.chart', ['series' => $spendSeries, 'label' => 'Spend'])
        </div>
    </section>

    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:16px;">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Top advertisers</h2>
                <span class="cell-sub">By spend in window</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $topAdvertisers])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Audience mix</h2>
                <span class="cell-sub">Impressions by targeting</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $audienceItems])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Location mix</h2>
                <span class="cell-sub">Impressions by target location</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $locationItems])
            </div>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Daily breakdown</h2>
            <span class="badge is-gray">{{ number_format($dailyRows->count()) }} days</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Day</th>
                        <th class="num">Impressions</th>
                        <th class="num">Reach</th>
                        <th class="num">Clicks</th>
                        <th class="num">CTR</th>
                        <th class="num">Spend</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($dailyRows as $row)
                        @php($dayImpressions = (int) $row->impressions)
                        @php($dayClicks = (int) $row->clicks)
                        <tr>
                            <td>{{ \Illuminate\Support\Carbon::parse($row->day)->format('M j, Y') }}</td>
                            <td class="num">{{ number_format($dayImpressions) }}</td>
                            <td class="num">{{ number_format((int) $row->reach) }}</td>
                            <td class="num">{{ number_format($dayClicks) }}</td>
                            <td class="num">{{ number_format($dayImpressions > 0 ? $dayClicks / $dayImpressions * 100 : 0, 2) }}%</td>
                            <td class="num">{{ number_format((int) $row->spend) }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No delivery recorded in this window.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
