@extends('admin.layouts.app')

@section('title', 'Advertise · Campaigns')
@section('heading', 'Advertise')
@section('subheading', 'Every self-serve campaign with delivery and billing state')

@section('content')
    @include('admin.ads.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Campaigns</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">All self-serve campaigns</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Awaiting review</span>
            <span class="stat-value">{{ number_format($stats['pending']) }}</span>
            <span class="stat-hint">Need a moderation decision</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Active</span>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <span class="stat-hint">Currently delivering</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Impressions</span>
            <span class="stat-value">{{ number_format($stats['impressions']) }}</span>
            <span class="stat-hint">{{ number_format($stats['clicks']) }} clicks</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Spend</span>
            <span class="stat-value">{{ number_format($stats['spend']) }}</span>
            <span class="stat-hint">of {{ number_format($stats['budget']) }} budget</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.ads.campaigns') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search campaign or advertiser">
                <select class="select" name="state" onchange="this.form.submit()">
                    <option value="all" @selected($state === 'all')>All statuses</option>
                    <option value="pending" @selected($state === 'pending')>Awaiting review ({{ number_format($counts['pending'] ?? 0) }})</option>
                    <option value="active" @selected($state === 'active')>Active ({{ number_format($counts['active'] ?? 0) }})</option>
                    <option value="paused" @selected($state === 'paused')>Paused ({{ number_format($counts['paused'] ?? 0) }})</option>
                    <option value="completed" @selected($state === 'completed')>Completed ({{ number_format($counts['completed'] ?? 0) }})</option>
                    <option value="cancelled" @selected($state === 'cancelled')>Cancelled ({{ number_format($counts['cancelled'] ?? 0) }})</option>
                    <option value="rejected" @selected($state === 'rejected')>Rejected ({{ number_format($counts['rejected'] ?? 0) }})</option>
                </select>
                <select class="select" name="slot" onchange="this.form.submit()">
                    <option value="all" @selected($slot === 'all')>All placements</option>
                    @foreach ($slots as $option)
                        <option value="{{ $option }}" @selected($slot === $option)>{{ \Illuminate\Support\Str::headline($option) }}</option>
                    @endforeach
                </select>
                <select class="select" name="sort" onchange="this.form.submit()">
                    <option value="newest" @selected($sort === 'newest')>Newest first</option>
                    <option value="oldest" @selected($sort === 'oldest')>Oldest first</option>
                    <option value="spend" @selected($sort === 'spend')>Highest spend</option>
                    <option value="budget" @selected($sort === 'budget')>Largest budget</option>
                    <option value="impressions" @selected($sort === 'impressions')>Most impressions</option>
                    <option value="clicks" @selected($sort === 'clicks')>Most clicks</option>
                </select>
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $state !== 'all' || $slot !== 'all' || request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route('admin.ads.campaigns') }}">Reset</a>
                @endif
            </form>
            <div style="display:flex;gap:8px;align-items:center;">
                <a class="btn btn-sm" href="{{ route('admin.ads.export', request()->query()) }}">Export CSV</a>
                <span class="badge is-gray">{{ number_format($campaigns->total()) }} campaigns</span>
            </div>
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
                        <th>Schedule</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($campaigns as $campaign)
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
                                @if ($campaign->tagline)
                                    <div class="cell-sub">{{ $campaign->tagline }}</div>
                                @endif
                                <div class="cell-sub mono">#{{ $campaign->id }}</div>
                            </td>
                            <td>
                                @if ($campaign->user)
                                    <div class="cell-main">
                                        <a href="{{ route('admin.users.show', $campaign->user) }}">{{ $campaign->user->displayName() }}</a>
                                    </div>
                                    <div class="cell-sub mono">#{{ $campaign->user_id }}</div>
                                @else
                                    <div class="cell-main">Deleted member</div>
                                    <div class="cell-sub mono">#{{ $campaign->user_id }}</div>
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
                                <div class="cell-sub">
                                    {{ number_format($campaign->reach_count) }} reach ·
                                    {{ number_format($campaign->clicks_count) }} clicks
                                </div>
                            </td>
                            <td>
                                <span class="badge {{ $badge }}">
                                    {{ $campaign->status === 'pending' ? 'Awaiting review' : ucfirst($campaign->status) }}
                                </span>
                            </td>
                            <td class="cell-sub">
                                {{ $campaign->starts_at?->format('M j, Y') ?? '—' }}
                                <div>→ {{ $campaign->ends_at?->format('M j, Y') ?? '—' }}</div>
                            </td>
                            <td>
                                <a class="btn btn-sm" href="{{ route('admin.ads.show', $campaign) }}">View</a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="empty">No ad campaigns match these filters.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $campaigns])
        </div>
    </section>
@endsection
