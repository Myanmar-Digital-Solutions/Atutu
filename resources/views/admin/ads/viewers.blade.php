@extends('admin.layouts.app')

@section('title', 'Advertise · Viewers')
@section('heading', 'Advertise')
@section('subheading', 'Who has been served a campaign and who clicked through')

@section('content')
    @include('admin.ads.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Ad serves</span>
            <span class="stat-value">{{ number_format($stats['viewers']) }}</span>
            <span class="stat-hint">Viewer and campaign pairs</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Unique viewers</span>
            <span class="stat-value">{{ number_format($stats['unique']) }}</span>
            <span class="stat-hint">Distinct accounts reached</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Clicked</span>
            <span class="stat-value">{{ number_format($stats['clicked']) }}</span>
            <span class="stat-hint">{{ number_format($stats['rate'], 2) }}% of serves</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.ads.viewers') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search viewer, member id or campaign">
                <select class="select" name="clicked" onchange="this.form.submit()">
                    <option value="all" @selected($clicked === 'all')>All viewers</option>
                    <option value="yes" @selected($clicked === 'yes')>Clicked</option>
                    <option value="no" @selected($clicked === 'no')>Not clicked</option>
                </select>
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $clicked !== 'all')
                    <a class="btn btn-muted" href="{{ route('admin.ads.viewers') }}">Reset</a>
                @endif
            </form>
            <span class="badge is-gray">{{ number_format($viewers->total()) }} rows</span>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Viewer</th>
                        <th>Campaign</th>
                        <th>First seen</th>
                        <th>Clicked</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($viewers as $viewer)
                        <tr>
                            <td>
                                @if ($viewer->user)
                                    <div class="cell-main">
                                        <a href="{{ route('admin.users.show', $viewer->user) }}">{{ $viewer->user->displayName() }}</a>
                                    </div>
                                    <div class="cell-sub mono">{{ $viewer->user->phone ?: '#'.$viewer->user_id }}</div>
                                @else
                                    <div class="cell-main">Deleted member</div>
                                    <div class="cell-sub mono">#{{ $viewer->user_id }}</div>
                                @endif
                            </td>
                            <td>
                                @if ($viewer->campaign)
                                    <div class="cell-main">
                                        <a href="{{ route('admin.ads.show', $viewer->campaign) }}">{{ $viewer->campaign->headline }}</a>
                                    </div>
                                    <div class="cell-sub mono">
                                        #{{ $viewer->campaign->id }} · {{ ucfirst($viewer->campaign->status) }}
                                    </div>
                                @else
                                    <div class="cell-main">Deleted campaign</div>
                                    <div class="cell-sub mono">#{{ $viewer->ad_campaign_id }}</div>
                                @endif
                            </td>
                            <td class="cell-sub">{{ $viewer->first_seen_at?->format('M j, Y H:i') ?? '—' }}</td>
                            <td>
                                @if ($viewer->clicked_at)
                                    <span class="badge is-green">Yes</span>
                                    <span class="cell-sub">{{ $viewer->clicked_at->format('M j, Y H:i') }}</span>
                                @else
                                    <span class="badge is-gray">No</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="empty">No ad serves match these filters.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $viewers])
        </div>
    </section>
@endsection
