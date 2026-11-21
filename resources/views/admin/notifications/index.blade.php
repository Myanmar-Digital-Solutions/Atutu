@extends('admin.layouts.app')

@section('title', 'Notifications')
@section('heading', 'Notifications')
@section('subheading', 'In-app notification feed, delivery health and admin broadcasts')

@section('content')
    @include('admin.notifications.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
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
        <div class="stat is-blue">
            <span class="stat-label">Sent today</span>
            <span class="stat-value">{{ number_format($stats['today']) }}</span>
            <span class="stat-hint">Since midnight</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Recipients</span>
            <span class="stat-value">{{ number_format($stats['recipients']) }}</span>
            <span class="stat-hint">Members with notifications</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Types</span>
            <span class="stat-value">{{ number_format($stats['types']) }}</span>
            <span class="stat-hint">Distinct notification kinds</span>
        </div>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Notifications sent</h2>
                <a class="btn btn-sm" href="{{ route('admin.notifications.export', request()->query()) }}">Export CSV</a>
            </div>
            <div class="panel-body">
                @include('admin.partials.chart', ['series' => $series, 'label' => 'Notifications'])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Top types</h2>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $typeBreakdown])
            </div>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Latest notifications</h2>
            <div style="display:flex;gap:8px;">
                <a class="btn btn-sm" href="{{ route('admin.notifications.feed') }}">View all</a>
                <a class="btn btn-sm btn-primary" href="{{ route('admin.notifications.compose') }}">New broadcast</a>
            </div>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Recipient</th>
                        <th>Type</th>
                        <th>Title</th>
                        <th>State</th>
                        <th>Created</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($recentNotifications as $notification)
                        <tr>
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
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="empty">No notifications have been sent yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">How notifications work</h2>
            </div>
            <div class="panel-body">
                <div class="notice">Notifications are stored in the app feed and delivered to the recipient's devices. Members can mark them read individually or all at once from the API.</div>
                <div class="detail-grid" style="padding: 16px 0 0;">
                    <div>
                        <div class="detail-label">Feed limit</div>
                        <div class="detail-value">{{ number_format(config('atutu.notifications.feed_limit', 30)) }} per page</div>
                    </div>
                    <div>
                        <div class="detail-label">Types in feed</div>
                        <div class="detail-value">{{ number_format($types->count()) }}</div>
                    </div>
                    <div>
                        <div class="detail-label">Unread</div>
                        <div class="detail-value">{{ number_format($stats['unread']) }}</div>
                    </div>
                    <div>
                        <div class="detail-label">Recipients</div>
                        <div class="detail-value">{{ number_format($stats['recipients']) }}</div>
                    </div>
                </div>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Send a broadcast</h2>
                <a class="btn btn-sm btn-primary" href="{{ route('admin.notifications.compose') }}">Compose</a>
            </div>
            <div class="panel-body">
                <div class="notice">Broadcasts reach every active user (or one user) through the in-app feed and push channel. Pick an audience and send the message from the broadcast workspace.</div>
                <div class="detail-grid" style="padding: 16px 0 0;">
                    <div>
                        <div class="detail-label">Audiences</div>
                        <div class="detail-value">All active members or a single member</div>
                    </div>
                    <div>
                        <div class="detail-label">Delivery</div>
                        <div class="detail-value">In-app feed plus push notifications</div>
                    </div>
                </div>
            </div>
        </section>
    </div>
@endsection
