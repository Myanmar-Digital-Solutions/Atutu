@extends('admin.layouts.app')

@section('title', 'Income universe')
@section('heading', 'Income universe')
@section('subheading', 'Every stream members earn from, the high-earner leaderboard and public income profiles')

@section('content')
    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Active earners</span>
            <span class="stat-value">{{ number_format($stats['earners']) }}</span>
            <span class="stat-hint">Members with income in the last 12 months</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Member income (12m)</span>
            <span class="stat-value">{{ number_format($stats['lifetime_12m']) }}</span>
            <span class="stat-hint">Average {{ number_format($stats['avg_12m']) }} per earner</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">This month</span>
            <span class="stat-value">{{ number_format($stats['this_month']) }}</span>
            <span class="stat-hint">{{ number_format($stats['last_30_days']) }} in the last 30 days · {{ number_format($stats['payouts_30d']) }} payouts</span>
        </div>
        <div class="stat is-gray">
            <span class="stat-label">Public profiles</span>
            <span class="stat-value">{{ number_format($stats['public_profiles']) }}</span>
            <span class="stat-hint">of {{ number_format($stats['profiles']) }} · {{ number_format($stats['amounts_shown']) }} show amounts</span>
        </div>
    </div>

    <div class="two-col">
        <section class="panel">
            <div class="panel-head">
                <strong>Income streams</strong>
                <form method="GET" action="{{ route('admin.economy.index') }}">
                    <select class="select" name="period" onchange="this.form.submit()">
                        <option value="30d" @selected($period === '30d')>Last 30 days</option>
                        <option value="12m" @selected($period === '12m')>Last 12 months</option>
                        <option value="all" @selected($period === 'all')>All time</option>
                    </select>
                </form>
            </div>
            <div class="bar-list">
                @forelse ($categories as $category)
                    <div class="bar-row">
                        <span class="bar-label">{{ $category['label'] }}</span>
                        <span class="bar-track">
                            <span class="bar-fill {{ $loop->index === 0 ? 'is-green' : ($loop->index === 1 ? '' : 'is-amber') }}" style="width: {{ max(2, (int) round($category['share_bps'] / 100)) }}%"></span>
                        </span>
                        <span class="bar-value">{{ number_format($category['amount']) }} <span class="cell-sub">({{ number_format($category['count']) }})</span></span>
                    </div>
                @empty
                    <p class="help">No income has been recorded for this period yet.</p>
                @endforelse
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <strong>Top earners</strong>
                <span class="help">{{ $period === '30d' ? 'Last 30 days' : ($period === '12m' ? 'Last 12 months' : 'All time') }}</span>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Member</th>
                            <th>Tier</th>
                            <th>Earned</th>
                            <th>Profile</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($leaderboard as $entry)
                            <tr>
                                <td class="num">{{ $entry['rank'] }}</td>
                                <td>
                                    <div class="cell-main"><a href="{{ route('admin.users.show', $entry['user']['id']) }}">{{ $entry['user']['name'] }}</a></div>
                                    <div class="cell-sub">{{ $entry['user']['phone'] }}</div>
                                </td>
                                <td><span class="badge is-gray tiny">{{ $entry['tier']['label'] }}</span></td>
                                <td class="num">{{ number_format($entry['amount']) }}</td>
                                <td>
                                    @if ($entry['profile_id'] !== null)
                                        <a class="btn btn-sm" href="{{ route('admin.economy.profiles.show', $entry['profile_id']) }}">Open</a>
                                    @else
                                        <span class="badge is-gray tiny">No profile</span>
                                    @endif
                                    <div class="cell-sub">{{ $entry['is_public'] ? 'Public' : 'Private' }}{{ $entry['show_amounts'] ? ' · amounts shown' : '' }}</div>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5"><p class="help">No earners for this period.</p></td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.economy.index') }}">
                <input type="hidden" name="period" value="{{ $period }}">
                <input class="input" type="search" name="q" value="{{ $q }}" placeholder="Search member, username, phone or headline">
                <select class="select" name="state" onchange="this.form.submit()">
                    <option value="all" @selected($state === 'all')>All profiles</option>
                    <option value="public" @selected($state === 'public')>Public</option>
                    <option value="private" @selected($state === 'private')>Private</option>
                </select>
                <select class="select" name="amounts" onchange="this.form.submit()">
                    <option value="all" @selected($amounts === 'all')>Amounts: all</option>
                    <option value="shown" @selected($amounts === 'shown')>Amounts shown</option>
                    <option value="hidden" @selected($amounts === 'hidden')>Amounts hidden</option>
                </select>
                <select class="select" name="goal" onchange="this.form.submit()">
                    <option value="all" @selected($goal === 'all')>Goal: all</option>
                    <option value="set" @selected($goal === 'set')>Goal set</option>
                    <option value="unset" @selected($goal === 'unset')>No goal</option>
                </select>
                <select class="select" name="sort" onchange="this.form.submit()">
                    <option value="newest" @selected($sort === 'newest')>Newest first</option>
                    <option value="updated" @selected($sort === 'updated')>Recently updated</option>
                    <option value="goal" @selected($sort === 'goal')>Highest goal</option>
                </select>
                <button class="btn" type="submit">Filter</button>
                @if ($q !== '' || $state !== 'all' || $amounts !== 'all' || $goal !== 'all')
                    <a class="btn btn-muted" href="{{ route('admin.economy.index', ['period' => $period]) }}">Reset</a>
                @endif
            </form>
            <div class="profile-actions">
                <a class="btn btn-sm" href="{{ route('admin.economy.export', request()->query()) }}">Export profiles</a>
                <a class="btn btn-sm" href="{{ route('admin.economy.earnings.export', ['period' => $period]) }}">Export streams</a>
                <span class="badge is-gray">{{ number_format($profiles->total()) }} profiles</span>
            </div>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Member</th>
                        <th>Headline</th>
                        <th>Streams</th>
                        <th>Monthly goal</th>
                        <th>Visibility</th>
                        <th>Updated</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($profiles as $profile)
                        <tr>
                            <td>
                                @if ($profile->user)
                                    <div class="cell-main"><a href="{{ route('admin.users.show', $profile->user_id) }}">{{ $profile->user->displayName() }}</a></div>
                                    <div class="cell-sub">{{ $profile->user->phone }}{{ $profile->user->username ? ' · @'.$profile->user->username : '' }}</div>
                                @else
                                    <span class="badge is-gray">Deleted member</span>
                                @endif
                            </td>
                            <td>
                                <div class="cell-main">{{ $profile->headline ?: '—' }}</div>
                                <div class="cell-sub">{{ \App\Modules\Wallet\Support\Money::label($profile->currency) }}</div>
                            </td>
                            <td>
                                @php($keys = collect($profile->categories ?? [])->filter(fn ($key) => $catalog->has($key)))
                                @if ($keys->isEmpty())
                                    <span class="badge is-gray tiny">No streams selected</span>
                                @else
                                    @foreach ($keys as $key)
                                        <span class="badge is-blue tiny">{{ $catalog[$key]['label'] }}</span>
                                    @endforeach
                                @endif
                            </td>
                            <td class="num">{{ $profile->monthly_goal ? number_format((int) $profile->monthly_goal) : '—' }}</td>
                            <td>
                                @if ($profile->is_public)
                                    <span class="badge is-green">Public</span>
                                @else
                                    <span class="badge is-gray">Private</span>
                                @endif
                                <div class="cell-sub">{{ $profile->show_amounts ? 'Amounts shown' : 'Amounts hidden' }}</div>
                            </td>
                            <td class="num">{{ $profile->updated_at?->format('M j, Y') }}</td>
                            <td>
                                <div class="profile-actions">
                                    <a class="btn btn-sm" href="{{ route('admin.economy.profiles.show', $profile) }}">View</a>
                                    <form method="POST" action="{{ route('admin.economy.profiles.visibility', $profile) }}">
                                        @csrf
                                        <input type="hidden" name="is_public" value="{{ $profile->is_public ? '0' : '1' }}">
                                        <button class="btn btn-sm" type="submit">{{ $profile->is_public ? 'Hide' : 'Publish' }}</button>
                                    </form>
                                    <form method="POST" action="{{ route('admin.economy.profiles.amounts', $profile) }}">
                                        @csrf
                                        <input type="hidden" name="show_amounts" value="{{ $profile->show_amounts ? '0' : '1' }}">
                                        <button class="btn btn-sm" type="submit">{{ $profile->show_amounts ? 'Hide amounts' : 'Show amounts' }}</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7"><p class="help">No income profiles match these filters.</p></td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($profiles->hasPages())
            <div class="panel-body">{{ $profiles->links() }}</div>
        @endif
    </section>
@endsection
