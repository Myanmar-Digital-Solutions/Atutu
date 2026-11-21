@extends('admin.layouts.app')

@section('title', $mode === 'unread' ? 'Unread notifications' : 'Notification feed')
@section('heading', 'Notifications')
@section('subheading', $mode === 'unread'
    ? 'Everything still waiting to be opened'
    : 'Every in-app notification stored for recipients')

@section('content')
    @include('admin.notifications.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Feed size</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">Stored notifications</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Unread</span>
            <span class="stat-value">{{ number_format($stats['unread']) }}</span>
            <span class="stat-hint">Waiting to be opened</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Read</span>
            <span class="stat-value">{{ number_format($stats['read']) }}</span>
            <span class="stat-hint">{{ $stats['read_rate'] }}% read rate</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Sent today</span>
            <span class="stat-value">{{ number_format($stats['today']) }}</span>
            <span class="stat-hint">Since midnight</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ $formAction }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search title, body or member">
                @if ($userId > 0)
                    <input type="hidden" name="user" value="{{ $userId }}">
                @endif
                <select class="select" name="type" onchange="this.form.submit()">
                    <option value="all">All types</option>
                    @foreach ($types as $option)
                        <option value="{{ $option }}" @selected($type === $option)>{{ $option }}</option>
                    @endforeach
                </select>
                @if ($mode !== 'unread')
                    <select class="select" name="state" onchange="this.form.submit()">
                        <option value="all" @selected($state === 'all')>All states</option>
                        <option value="unread" @selected($state === 'unread')>Unread</option>
                        <option value="read" @selected($state === 'read')>Read</option>
                    </select>
                @endif
                <select class="select" name="sort" onchange="this.form.submit()">
                    <option value="newest" @selected($sort === 'newest')>Newest first</option>
                    <option value="oldest" @selected($sort === 'oldest')>Oldest first</option>
                </select>
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $type !== 'all' || ($mode !== 'unread' && $state !== 'all') || $userId > 0 || request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ $formAction }}">Reset</a>
                @endif
            </form>
            <span class="badge is-gray">{{ number_format($notifications->total()) }} notifications</span>
        </div>

        @if ($userId > 0)
            <div class="panel-body">
                <div class="notice">
                    Showing the feed for
                    <strong>{{ $recipient?->displayName() ?? 'deleted user #'.$userId }}</strong>.
                    <a href="{{ $formAction }}">Clear recipient filter</a>
                </div>
            </div>
        @endif

        <form method="POST" action="{{ route('admin.notifications.bulk') }}" id="notifications-bulk">
            @csrf
            <div class="bulk-bar">
                <select class="select" name="action" required>
                    <option value="read" @selected($mode === 'unread')>Mark as read</option>
                    <option value="unread">Mark as unread</option>
                    <option value="delete">Delete selected</option>
                </select>
                <button class="btn btn-sm btn-primary" type="submit" onclick="return confirm('Apply this action to the selected notifications?');">Apply to selected</button>
                <span class="help">Deleted notifications disappear from the customer feed.</span>
                <a class="btn btn-sm" href="{{ route('admin.notifications.export', $mode === 'unread' ? array_merge(request()->query(), ['state' => 'unread']) : request()->query()) }}">Export CSV</a>
            </div>
        </form>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th class="check-cell"><input type="checkbox" id="notifications-check-all" form="notifications-bulk" aria-label="Select all notifications"></th>
                        <th>Recipient</th>
                        <th>Type</th>
                        <th>Title</th>
                        <th>State</th>
                        <th>Created</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($notifications as $notification)
                        <tr>
                            <td class="check-cell"><input type="checkbox" name="ids[]" form="notifications-bulk" value="{{ $notification->id }}" aria-label="Select notification"></td>
                            <td>
                                <div class="cell-main">
                                    @if ($notification->user)
                                        <a href="{{ route('admin.users.show', $notification->user_id) }}">{{ $notification->user->displayName() }}</a>
                                    @else
                                        Deleted member
                                    @endif
                                </div>
                                <div class="cell-sub mono">{{ $notification->user?->phone }}</div>
                            </td>
                            <td class="cell-sub mono">{{ $notification->type }}</td>
                            <td>
                                <div class="cell-main">{{ $notification->title }}</div>
                                @if ($notification->body)
                                    <div class="cell-sub">{{ \Illuminate\Support\Str::limit($notification->body, 80) }}</div>
                                @endif
                            </td>
                            <td>
                                @if ($notification->isRead())
                                    <span class="badge is-gray">Read</span>
                                @else
                                    <span class="badge is-amber">Unread</span>
                                @endif
                            </td>
                            <td class="cell-sub">{{ $notification->created_at?->format('M j, Y H:i') }}</td>
                            <td>
                                <form method="POST" action="{{ route('admin.notifications.destroy', $notification) }}" onsubmit="return confirm('Delete this notification?');">
                                    @csrf
                                    @method('DELETE')
                                    <button class="btn btn-sm btn-danger" type="submit">Delete</button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">
                                {{ $mode === 'unread' ? 'No unread notifications match this filter.' : 'No notifications match this filter.' }}
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $notifications])
        </div>
    </section>

    <script>
        (function () {
            var all = document.getElementById('notifications-check-all');
            if (!all) { return; }
            all.addEventListener('change', function () {
                document.querySelectorAll('input[name="ids[]"][form="notifications-bulk"]').forEach(function (box) {
                    box.checked = all.checked;
                });
            });
        })();
    </script>
@endsection
