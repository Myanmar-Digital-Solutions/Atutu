@extends('admin.layouts.app')

@section('title', 'Members')
@section('heading', 'Members')
@section('subheading', 'Accounts, verification and moderation at a glance')

@section('content')
    @include('admin.users.partials.module-tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">User base</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">All registered accounts</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Active</span>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <span class="stat-hint">Not banned or deactivated</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">New in 7 days</span>
            <span class="stat-value">{{ number_format($stats['new_7d']) }}</span>
            <span class="stat-hint">Sign-ups this week</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Verified</span>
            <span class="stat-value">{{ number_format($stats['verified']) }}</span>
            <span class="stat-hint">Verified badge holders</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Banned</span>
            <span class="stat-value">{{ number_format($stats['banned']) }}</span>
            <span class="stat-hint">Access revoked</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Seen in 24h</span>
            <span class="stat-value">{{ number_format($stats['online_24h']) }}</span>
            <span class="stat-hint">Recently online</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Sign-ups</h2>
            <a class="btn btn-sm" href="{{ route('admin.users.index') }}">All users</a>
        </div>
        <div class="panel-body">
            @include('admin.partials.chart', ['series' => $series, 'label' => 'Sign-ups'])
        </div>
    </section>

    <div class="queue-grid">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Recent sign-ups</h2>
                <a class="btn btn-sm" href="{{ route('admin.users.index', ['sort' => 'newest']) }}">View all</a>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Member</th>
                            <th>Joined</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($recentUsers as $user)
                            <tr>
                                <td>
                                    <div class="user-cell">
                                        <x-admin-avatar :user="$user" />
                                        <div>
                                            <div class="cell-main"><a href="{{ route('admin.users.show', $user) }}">{{ $user->displayName() }}</a></div>
                                            <div class="cell-sub mono">{{ $user->phone }}</div>
                                        </div>
                                    </div>
                                </td>
                                <td class="cell-sub">{{ $user->created_at?->diffForHumans() }}</td>
                                <td>
                                    @if ($user->isBanned())
                                        <span class="badge is-red">Banned</span>
                                    @elseif ($user->isDeactivated())
                                        <span class="badge is-amber">Deactivated</span>
                                    @elseif ($user->isVerified())
                                        <span class="badge is-violet">Verified</span>
                                    @else
                                        <span class="badge is-green">Active</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="3" class="empty">No sign-ups yet.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Flagged accounts</h2>
                <a class="btn btn-sm" href="{{ route('admin.users.banned') }}">Banned</a>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Member</th>
                            <th>State</th>
                            <th>Since</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($flaggedUsers as $user)
                            <tr>
                                <td>
                                    <div class="cell-main"><a href="{{ route('admin.users.show', $user) }}">{{ $user->displayName() }}</a></div>
                                    <div class="cell-sub mono">{{ $user->phone }}</div>
                                </td>
                                <td>
                                    @if ($user->isBanned())
                                        <span class="badge is-red">Banned</span>
                                    @else
                                        <span class="badge is-amber">Deactivated</span>
                                    @endif
                                </td>
                                <td class="cell-sub">{{ ($user->banned_at ?? $user->deactivated_at)?->diffForHumans() }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="3" class="empty">No banned or deactivated accounts.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Administrators</h2>
                <a class="btn btn-sm" href="{{ route('admin.users.admins') }}">View all</a>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Member</th>
                            <th>Last seen</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($adminUsers as $user)
                            <tr>
                                <td>
                                    <div class="cell-main"><a href="{{ route('admin.users.show', $user) }}">{{ $user->displayName() }}</a></div>
                                    <div class="cell-sub mono">{{ $user->phone }}</div>
                                </td>
                                <td class="cell-sub">{{ $user->last_seen_at?->diffForHumans() ?? 'Never' }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="2" class="empty">No administrator accounts.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>
@endsection
