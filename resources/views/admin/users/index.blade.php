@extends('admin.layouts.app')

@section('title', $config['title'])
@section('heading', 'Members')
@section('subheading', $config['heading'].' · '.$config['subheading'])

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
            <a class="btn btn-sm" href="{{ route('admin.users.export.csv', array_merge(request()->query(), ['status' => $status, 'role' => $role])) }}">Export CSV</a>
        </div>
        <div class="panel-body">
            @include('admin.partials.chart', ['series' => $series, 'label' => 'Sign-ups'])
        </div>
    </section>

    <section class="panel is-tall">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.users.index') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search name, phone, username or email">
                @if ($section === 'all')
                    <select class="select" name="status" onchange="this.form.submit()">
                        <option value="all" @selected($status === 'all')>All statuses</option>
                        <option value="active" @selected($status === 'active')>Active</option>
                        <option value="verified" @selected($status === 'verified')>Verified</option>
                        <option value="banned" @selected($status === 'banned')>Banned</option>
                        <option value="deactivated" @selected($status === 'deactivated')>Deactivated</option>
                    </select>
                    <select class="select" name="role" onchange="this.form.submit()">
                        <option value="all" @selected($role === 'all')>All roles</option>
                        <option value="admins" @selected($role === 'admins')>Admins</option>
                        <option value="users" @selected($role === 'users')>Standard members</option>
                    </select>
                    <select class="select" name="type" onchange="this.form.submit()">
                        <option value="all" @selected($accountType === 'all')>All account types</option>
                        @foreach (\App\Modules\Users\Models\User::accountTypeOptions() as $type)
                            <option value="{{ $type['value'] }}" @selected($accountType === $type['value'])>{{ $type['label'] }}</option>
                        @endforeach
                    </select>
                @endif
                <select class="select" name="sort" onchange="this.form.submit()">
                    <option value="newest" @selected($sort === 'newest')>Newest first</option>
                    <option value="oldest" @selected($sort === 'oldest')>Oldest first</option>
                    <option value="messages" @selected($sort === 'messages')>Most messages</option>
                    <option value="last_seen" @selected($sort === 'last_seen')>Recently seen</option>
                    <option value="name" @selected($sort === 'name')>Name A–Z</option>
                </select>
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || request('from') || request('to') || ($section === 'all' && ($status !== 'all' || $role !== 'all' || $accountType !== 'all')))
                    <a class="btn btn-muted" href="{{ route($config['route']) }}">Reset</a>
                @endif
            </form>
            <span class="badge is-gray">{{ number_format($users->total()) }} members</span>
        </div>

        <form method="POST" action="{{ route('admin.users.bulk') }}" id="users-bulk">
            @csrf
            <div class="bulk-bar">
                <select class="select" name="action" required>
                    <option value="verify">Verify selected</option>
                    <option value="unverify">Remove verification</option>
                    <option value="ban">Ban selected</option>
                    <option value="unban">Unban selected</option>
                </select>
                <button class="btn btn-sm btn-primary" type="submit" onclick="return confirm('Apply this action to the selected users?');">Apply to selected</button>
                <span class="help">Tick rows below. Banned accounts lose their sessions immediately.</span>
            </div>

            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th class="check-cell"><input type="checkbox" id="users-check-all" aria-label="Select all members"></th>
                            @include('admin.partials.sort-header', ['key' => 'name', 'label' => 'User', 'current' => $sort])
                            <th>Phone</th>
                            <th>Account type</th>
                            @include('admin.partials.sort-header', ['key' => 'messages', 'label' => 'Msgs', 'current' => $sort, 'numeric' => true])
                            <th class="num">Chats</th>
                            <th>Joined</th>
                            @include('admin.partials.sort-header', ['key' => 'last_seen', 'label' => 'Last seen', 'current' => $sort])
                            <th>Status</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($users as $user)
                            <tr>
                                <td class="check-cell"><input type="checkbox" name="ids[]" value="{{ $user->id }}" aria-label="Select {{ $user->displayName() }}"></td>
                                <td>
                                    <div class="user-cell">
                                        <x-admin-avatar :user="$user" />
                                        <div>
                                            <div class="cell-main">
                                                <a href="{{ route('admin.users.show', $user) }}">{{ $user->displayName() }}</a>
                                                @if ($user->isAdmin())
                                                    <span class="badge is-blue tiny">Admin</span>
                                                @endif
                                                @if ($user->isVerified())
                                                    <span class="badge is-violet tiny">Verified</span>
                                                @endif
                                            </div>
                                            <div class="cell-sub">
                                                #{{ $user->id }}@if ($user->username) · {{ '@'.$user->username }}@endif
                                                @if ($user->location) · {{ $user->location }}@endif
                                            </div>
                                        </div>
                                    </div>
                                </td>
                                <td class="mono">{{ $user->phone }}</td>
                                <td><span class="badge is-gray">{{ $user->accountTypeLabel() }}</span></td>
                                <td class="num">{{ number_format($user->messages_count) }}</td>
                                <td class="num">{{ number_format($user->conversations_count) }}</td>
                                <td class="cell-sub">{{ $user->created_at?->format('M j, Y') }}</td>
                                <td class="cell-sub">{{ $user->last_seen_at?->diffForHumans() ?? 'Never' }}</td>
                                <td>
                                    @if ($user->isBanned())
                                        <span class="badge is-red">Banned</span>
                                    @elseif ($user->isDeactivated())
                                        <span class="badge is-amber">Deactivated</span>
                                    @else
                                        <span class="badge is-green">Active</span>
                                    @endif
                                </td>
                                <td class="num">
                                    <a class="btn btn-sm" href="{{ route('admin.users.show', $user) }}">View</a>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="10" class="empty">No users match this search.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </form>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $users])
        </div>
    </section>

    <script>
        (function () {
            var all = document.getElementById('users-check-all');
            if (!all) { return; }
            all.addEventListener('change', function () {
                document.querySelectorAll('#users-bulk input[name="ids[]"]').forEach(function (box) {
                    box.checked = all.checked;
                });
            });
        })();
    </script>
@endsection
