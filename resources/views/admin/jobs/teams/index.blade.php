@extends('admin.layouts.app')

@section('title', 'Crews')
@section('heading', 'Jobs')
@section('subheading', 'Crews working as one unit, their earnings and reputation')

@section('content')
    @include('admin.jobs.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Crews</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">{{ number_format($stats['members']) }} active members</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Active</span>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <span class="stat-hint">{{ number_format($stats['verified']) }} verified</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Completed work</span>
            <span class="stat-value">{{ number_format($stats['completed']) }}</span>
            <span class="stat-hint">{{ number_format($stats['reviews']) }} reviews</span>
        </div>
        <div class="stat is-gray">
            <span class="stat-label">Member earnings</span>
            <span class="stat-value">{{ number_format($stats['earnings']) }}</span>
            <span class="stat-hint">{{ number_format($stats['suspended']) }} suspended crews</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.jobs.teams.index') }}">
                <input class="input" type="search" name="q" value="{{ $q }}" placeholder="Search crew, owner or phone">
                <input class="input" type="search" name="profession" value="{{ $profession }}" placeholder="Profession">
                <input class="input" type="search" name="city" value="{{ $city }}" placeholder="City">
                <select class="select" name="state" onchange="this.form.submit()">
                    <option value="all" @selected($state === 'all')>All states</option>
                    <option value="active" @selected($state === 'active')>Active</option>
                    <option value="inactive" @selected($state === 'inactive')>Inactive</option>
                    <option value="verified" @selected($state === 'verified')>Verified</option>
                    <option value="unverified" @selected($state === 'unverified')>Unverified</option>
                    <option value="suspended" @selected($state === 'suspended')>Suspended</option>
                    <option value="unlisted" @selected($state === 'unlisted')>Unlisted</option>
                </select>
                <select class="select" name="sort" onchange="this.form.submit()">
                    <option value="newest" @selected($sort === 'newest')>Newest first</option>
                    <option value="rating" @selected($sort === 'rating')>Highest rating</option>
                    <option value="earnings" @selected($sort === 'earnings')>Top earnings</option>
                    <option value="engagements" @selected($sort === 'engagements')>Most completed</option>
                    <option value="members" @selected($sort === 'members')>Most members</option>
                    <option value="name" @selected($sort === 'name')>Name A–Z</option>
                </select>
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($q !== '' || $profession !== '' || $city !== '' || $state !== 'all' || request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route('admin.jobs.teams.index') }}">Reset</a>
                @endif
            </form>
            <div class="profile-actions">
                <a class="btn btn-sm" href="{{ route('admin.jobs.teams.export', request()->query()) }}">Export CSV</a>
                <span class="badge is-gray">{{ number_format($teams->total()) }} crews</span>
            </div>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Crew</th>
                        <th>Owner</th>
                        <th>Members</th>
                        <th>Work</th>
                        <th>Earnings</th>
                        <th>Rating</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($teams as $team)
                        <tr>
                            <td>
                                <div class="cell-main">
                                    <a href="{{ route('admin.jobs.teams.show', $team) }}">{{ $team->name }}</a>
                                    @if ($team->is_verified)
                                        <span class="badge is-blue tiny">Verified</span>
                                    @endif
                                </div>
                                <div class="cell-sub">{{ $team->profession }}{{ $team->city ? ' · '.$team->city : '' }}</div>
                            </td>
                            <td>
                                @if ($team->owner)
                                    <div class="cell-main"><a href="{{ route('admin.users.show', $team->owner_id) }}">{{ $team->owner->displayName() }}</a></div>
                                    <div class="cell-sub">{{ $team->owner->phone }}</div>
                                @else
                                    <span class="badge is-gray">Unknown</span>
                                @endif
                            </td>
                            <td class="num">{{ number_format($team->members_count) }}</td>
                            <td class="num">{{ number_format($team->completed_engagements) }}</td>
                            <td class="num">{{ number_format((int) $team->earnings_total) }}</td>
                            <td class="num">{{ number_format((float) $team->rating_avg, 2) }} <span class="cell-sub">({{ number_format($team->reviews_count) }})</span></td>
                            <td>
                                @if ($team->suspended_at !== null)
                                    <span class="badge is-red">Suspended</span>
                                @elseif (! $team->is_active)
                                    <span class="badge is-gray">Inactive</span>
                                @else
                                    <span class="badge is-green">Active</span>
                                @endif
                                <div class="cell-sub">{{ ucfirst($team->visibility) }}</div>
                            </td>
                            <td>
                                <div class="profile-actions">
                                    <a class="btn btn-sm" href="{{ route('admin.jobs.teams.show', $team) }}">View</a>
                                    @if ($team->suspended_at !== null)
                                        <form method="POST" action="{{ route('admin.jobs.teams.reactivate', $team) }}">
                                            @csrf
                                            <button class="btn btn-sm" type="submit">Reactivate</button>
                                        </form>
                                    @else
                                        <form method="POST" action="{{ route('admin.jobs.teams.verify', $team) }}">
                                            @csrf
                                            <input type="hidden" name="verified" value="{{ $team->is_verified ? '0' : '1' }}">
                                            <button class="btn btn-sm" type="submit">{{ $team->is_verified ? 'Unverify' : 'Verify' }}</button>
                                        </form>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="empty">No crews match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $teams])
        </div>
    </section>
@endsection
