@extends('admin.layouts.app')

@section('title', 'Notification types')
@section('heading', 'Notifications')
@section('subheading', 'Delivery and read-through for every notification kind')

@section('content')
    @include('admin.notifications.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Types</span>
            <span class="stat-value">{{ number_format($stats['types']) }}</span>
            <span class="stat-hint">Distinct notification kinds</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Deliveries</span>
            <span class="stat-value">{{ number_format($stats['deliveries']) }}</span>
            <span class="stat-hint">Notifications in the feed</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Active today</span>
            <span class="stat-value">{{ number_format($stats['today']) }}</span>
            <span class="stat-hint">Types sent since midnight</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Top type</span>
            <span class="stat-value" style="font-size: 18px;">{{ $stats['top'] }}</span>
            <span class="stat-hint">{{ number_format($stats['top_total']) }} notifications</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Type breakdown</h2>
        </div>
        <form class="filters" method="GET" action="{{ route('admin.notifications.types') }}">
            <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search type">
            <select class="select" name="sort" onchange="this.form.submit()">
                <option value="total" @selected($sort === 'total')>Most sent</option>
                <option value="unread" @selected($sort === 'unread')>Most unread</option>
                <option value="recent" @selected($sort === 'recent')>Recently sent</option>
                <option value="name" @selected($sort === 'name')>Type name</option>
            </select>
            <button class="btn" type="submit">Search</button>
            @if ($search !== '' || $sort !== 'total')
                <a class="btn btn-muted" href="{{ route('admin.notifications.types') }}">Reset</a>
            @endif
            <span class="badge is-gray">{{ number_format($types->total()) }} types</span>
        </form>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Type</th>
                        <th class="num">Sent</th>
                        <th class="num">Recipients</th>
                        <th class="num">Unread</th>
                        <th class="num">Read rate</th>
                        <th>Last sent</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($types as $type)
                        @php
                            $total = (int) $type->total;
                            $unread = (int) $type->unread;
                            $readRate = $total > 0 ? (int) round(($total - $unread) / $total * 100) : 0;
                        @endphp
                        <tr>
                            <td class="mono">{{ $type->type }}</td>
                            <td class="num"><strong>{{ number_format($total) }}</strong></td>
                            <td class="num">{{ number_format((int) $type->recipients) }}</td>
                            <td class="num">
                                @if ($unread > 0)
                                    <span class="badge is-amber">{{ number_format($unread) }}</span>
                                @else
                                    <span class="badge is-gray">0</span>
                                @endif
                            </td>
                            <td class="num">{{ $readRate }}%</td>
                            <td>
                                @if ($type->last_sent_at)
                                    {{ \Illuminate\Support\Carbon::parse($type->last_sent_at)->format('M j, Y H:i') }}
                                    <div class="cell-sub">{{ \Illuminate\Support\Carbon::parse($type->last_sent_at)->diffForHumans() }}</div>
                                @else
                                    <span class="cell-sub">—</span>
                                @endif
                            </td>
                            <td>
                                <a class="btn btn-sm" href="{{ route('admin.notifications.feed', ['type' => $type->type]) }}">View feed</a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No notification types match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $types])
        </div>
    </section>
@endsection
