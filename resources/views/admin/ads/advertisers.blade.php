@extends('admin.layouts.app')

@section('title', 'Advertise · Advertisers')
@section('heading', 'Advertise')
@section('subheading', 'Lifetime spend and delivery performance per advertiser')

@section('content')
    @php($currency = config('atutu.wallet.currency', 'ATT'))

    @include('admin.ads.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Advertisers</span>
            <span class="stat-value">{{ number_format($stats['advertisers']) }}</span>
            <span class="stat-hint">Have funded at least one campaign</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Delivering now</span>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <span class="stat-hint">With an active campaign</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Budget booked</span>
            <span class="stat-value">{{ number_format($stats['budget']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($currency) }} prepaid</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Billed</span>
            <span class="stat-value">{{ number_format($stats['spent']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($currency) }} from delivered impressions</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.ads.advertisers') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search advertiser name, phone or member id">
                <select class="select" name="sort" onchange="this.form.submit()">
                    <option value="spend" @selected($sort === 'spend')>Highest spend</option>
                    <option value="budget" @selected($sort === 'budget')>Largest budget</option>
                    <option value="impressions" @selected($sort === 'impressions')>Most impressions</option>
                    <option value="clicks" @selected($sort === 'clicks')>Most clicks</option>
                    <option value="campaigns" @selected($sort === 'campaigns')>Most campaigns</option>
                    <option value="newest" @selected($sort === 'newest')>Recently joined</option>
                </select>
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '')
                    <a class="btn btn-muted" href="{{ route('admin.ads.advertisers') }}">Reset</a>
                @endif
            </form>
            <span class="badge is-gray">{{ number_format($advertisers->total()) }} advertisers</span>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Advertiser</th>
                        <th class="num">Campaigns</th>
                        <th class="num">Budget · spent</th>
                        <th class="num">Impressions</th>
                        <th class="num">Clicks</th>
                        <th class="num">CTR</th>
                        <th>Last campaign</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($advertisers as $advertiser)
                        @php($impressions = (int) $advertiser->impressions_total)
                        @php($clicks = (int) $advertiser->clicks_total)
                        @php($ctr = $impressions > 0 ? round($clicks / $impressions * 100, 2) : 0.0)
                        <tr>
                            <td>
                                @if ($advertiser->user)
                                    <div class="cell-main">
                                        <a href="{{ route('admin.users.show', $advertiser->user) }}">{{ $advertiser->user->displayName() }}</a>
                                    </div>
                                    <div class="cell-sub mono">{{ $advertiser->user->phone ?: '#'.$advertiser->user_id }}</div>
                                @else
                                    <div class="cell-main">Deleted member</div>
                                    <div class="cell-sub mono">#{{ $advertiser->user_id }}</div>
                                @endif
                            </td>
                            <td class="num">
                                {{ number_format((int) $advertiser->campaigns_count) }}
                                <div class="cell-sub">{{ number_format((int) $advertiser->active_count) }} active</div>
                            </td>
                            <td class="num">
                                {{ number_format((int) $advertiser->budget_total) }}
                                <div class="cell-sub">{{ number_format((int) $advertiser->spent_total) }} spent</div>
                            </td>
                            <td class="num">{{ number_format($impressions) }}</td>
                            <td class="num">{{ number_format($clicks) }}</td>
                            <td class="num">{{ number_format($ctr, 2) }}%</td>
                            <td class="cell-sub">
                                {{ $advertiser->last_campaign_at ? \Illuminate\Support\Carbon::parse($advertiser->last_campaign_at)->format('M j, Y') : '—' }}
                            </td>
                            <td>
                                <a class="btn btn-sm" href="{{ route('admin.ads.campaigns', ['q' => $advertiser->user?->displayName() ?? $advertiser->user_id]) }}">Campaigns</a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="empty">No advertisers match this search.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $advertisers])
        </div>
    </section>
@endsection
