@extends('admin.layouts.app')

@section('title', 'Device events')
@section('heading', 'Devices')
@section('subheading', 'Telemetry sent by every app install')

@section('content')
    @include('admin.devices.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Total events</span>
            <span class="stat-value">{{ number_format($eventStats['total']) }}</span>
            <span class="stat-hint">All recorded telemetry</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Today</span>
            <span class="stat-value">{{ number_format($eventStats['today']) }}</span>
            <span class="stat-hint">Since midnight</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Event names</span>
            <span class="stat-value">{{ number_format($eventStats['names']) }}</span>
            <span class="stat-hint">Distinct types · 30 days</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Reporting devices</span>
            <span class="stat-value">{{ number_format($eventStats['devices_7d']) }}</span>
            <span class="stat-hint">Sent an event this week</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.devices.events') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search event, IP, install or device">
                <select class="select" name="event" onchange="this.form.submit()">
                    <option value="all">All events</option>
                    @foreach ($names as $name => $total)
                        <option value="{{ $name }}" @selected($eventName === $name)>{{ $name }}</option>
                    @endforeach
                </select>
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $eventName !== 'all' || request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route('admin.devices.events') }}">Reset</a>
                @endif
            </form>
            <span class="badge is-gray">{{ number_format($events->total()) }} events</span>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Event</th>
                        <th>Device</th>
                        <th>Member</th>
                        <th>IP</th>
                        <th>Occurred</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($events as $event)
                        <tr @if ($event->device) data-href="{{ route('admin.devices.show', $event->device) }}" @endif>
                            <td>
                                <div class="cell-main">{{ $event->name }}</div>
                                <div class="cell-sub mono">
                                    {{ $event->properties ? \Illuminate\Support\Str::limit(json_encode($event->properties), 90) : '—' }}
                                </div>
                            </td>
                            <td>
                                @if ($event->device)
                                    <div class="cell-main">
                                        <a href="{{ route('admin.devices.show', $event->device) }}">{{ $event->device->device_name ?: 'Device #'.$event->device->id }}</a>
                                    </div>
                                    <div class="cell-sub mono">{{ \Illuminate\Support\Str::limit($event->device->install_id, 22) }}</div>
                                @else
                                    <span class="cell-sub">Deleted device</span>
                                @endif
                            </td>
                            <td>
                                @if ($event->user)
                                    <div class="cell-main"><a href="{{ route('admin.users.show', $event->user_id) }}">{{ $event->user->displayName() }}</a></div>
                                    <div class="cell-sub mono">{{ $event->user->phone }}</div>
                                @else
                                    <span class="cell-sub">Anonymous</span>
                                @endif
                            </td>
                            <td class="cell-sub mono">{{ $event->ip_address ?: '—' }}</td>
                            <td class="cell-sub">{{ $event->occurred_at?->format('M j, Y H:i:s') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="empty">No events match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $events])
        </div>
    </section>
@endsection
