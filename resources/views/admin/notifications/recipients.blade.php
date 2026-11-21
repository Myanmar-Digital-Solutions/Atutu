@extends('admin.layouts.app')

@section('title', 'Notification recipients')
@section('heading', 'Notifications')
@section('subheading', 'Who is receiving notifications and how much they have opened')

@section('content')
    @include('admin.notifications.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Recipients</span>
            <span class="stat-value">{{ number_format($stats['recipients']) }}</span>
            <span class="stat-hint">Members with at least one notification</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Deliveries</span>
            <span class="stat-value">{{ number_format($stats['deliveries']) }}</span>
            <span class="stat-hint">Notifications in the feed</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Average per user</span>
            <span class="stat-value">{{ number_format($stats['average']) }}</span>
            <span class="stat-hint">Notifications each</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Most notified</span>
            <span class="stat-value">{{ number_format($stats['highest']) }}</span>
            <span class="stat-hint">Highest notifications for one user</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Recipient directory</h2>
        </div>
        <form class="filters" method="GET" action="{{ route('admin.notifications.recipients') }}">
            <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Name, username or phone">
            <select class="select" name="sort" onchange="this.form.submit()">
                <option value="total" @selected($sort === 'total')>Most notifications</option>
                <option value="unread" @selected($sort === 'unread')>Most unread</option>
                <option value="recent" @selected($sort === 'recent')>Recently notified</option>
            </select>
            <button class="btn" type="submit">Search</button>
            @if ($search !== '' || $sort !== 'total')
                <a class="btn btn-muted" href="{{ route('admin.notifications.recipients') }}">Reset</a>
            @endif
            <span class="badge is-gray">{{ number_format($recipients->total()) }} recipients</span>
        </form>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Recipient</th>
                        <th class="num">Notifications</th>
                        <th class="num">Unread</th>
                        <th class="num">Read rate</th>
                        <th>Last notified</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($recipients as $recipient)
                        @php
                            $total = (int) $recipient->total;
                            $unread = (int) $recipient->unread;
                            $readRate = $total > 0 ? (int) round(($total - $unread) / $total * 100) : 0;
                        @endphp
                        <tr>
                            <td>
                                <div class="cell-main">
                                    @if ($recipient->user)
                                        <a href="{{ route('admin.users.show', $recipient->user_id) }}">{{ $recipient->user->displayName() }}</a>
                                    @else
                                        Deleted member #{{ $recipient->user_id }}
                                    @endif
                                </div>
                                <div class="cell-sub mono">{{ $recipient->user?->phone }}</div>
                                @if ($recipient->user?->email)
                                    <div class="cell-sub">{{ $recipient->user->email }}</div>
                                @endif
                            </td>
                            <td class="num"><strong>{{ number_format($total) }}</strong></td>
                            <td class="num">
                                @if ($unread > 0)
                                    <span class="badge is-amber">{{ number_format($unread) }}</span>
                                @else
                                    <span class="badge is-gray">0</span>
                                @endif
                            </td>
                            <td class="num">{{ $readRate }}%</td>
                            <td>
                                @if ($recipient->last_sent_at)
                                    {{ \Illuminate\Support\Carbon::parse($recipient->last_sent_at)->format('M j, Y H:i') }}
                                    <div class="cell-sub">{{ \Illuminate\Support\Carbon::parse($recipient->last_sent_at)->diffForHumans() }}</div>
                                @else
                                    <span class="cell-sub">—</span>
                                @endif
                            </td>
                            <td>
                                <a class="btn btn-sm" href="{{ route('admin.notifications.feed', ['user' => $recipient->user_id]) }}">View feed</a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No recipients match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $recipients])
        </div>
    </section>
@endsection
