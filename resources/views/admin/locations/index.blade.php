@extends('admin.layouts.app')

@section('title', 'Locations')
@section('heading', 'Locations')
@section('subheading', 'GPS captured when members open a screen (opt-in, foreground only)')

@section('content')
    @include('admin.locations.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Pings today</span>
            <span class="stat-value">{{ number_format($stats['today']) }}</span>
            <span class="stat-hint">Screen views with GPS</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Members today</span>
            <span class="stat-value">{{ number_format($stats['users_today']) }}</span>
            <span class="stat-hint">Unique opted-in members</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Devices today</span>
            <span class="stat-value">{{ number_format($stats['devices_today']) }}</span>
            <span class="stat-hint">Unique installs</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Last hour</span>
            <span class="stat-value">{{ number_format($stats['last_hour']) }}</span>
            <span class="stat-hint">Recent activity</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Ping activity</h2>
            <div class="profile-actions">
                <form class="filters" method="GET" action="{{ route('admin.locations.index') }}">
                    @include('admin.partials.date-filter')
                    <button class="btn btn-sm" type="submit">Apply</button>
                </form>
                <a class="btn btn-sm" href="{{ route('admin.locations.reports', request()->query()) }}">Full report</a>
            </div>
        </div>
        <div class="panel-body">
            @include('admin.partials.chart', ['series' => $series, 'label' => 'Location pings'])
        </div>
    </section>

    @if ($screens->isNotEmpty())
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Top screens (7 days)</h2>
                <span class="badge is-gray">{{ number_format($screens->sum()) }} pings</span>
            </div>
            <div class="panel-body">
                <div class="chips">
                    @foreach ($screens as $name => $total)
                        <span class="chip">{{ $name }} <strong>{{ number_format($total) }}</strong></span>
                    @endforeach
                </div>
            </div>
        </section>
    @endif

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Recent pings</h2>
            <a class="btn btn-sm" href="{{ route('admin.locations.history') }}">View all history</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Captured</th>
                        <th>Member</th>
                        <th>Device</th>
                        <th>Screen</th>
                        <th>Coordinates</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($recent as $location)
                        <tr @if ($location->device_id) data-href="{{ route('admin.devices.show', $location->device_id) }}" @endif>
                            <td class="cell-sub">{{ $location->captured_at?->format('M j, H:i:s') }}</td>
                            <td>
                                @if ($location->user)
                                    <a class="cell-main" href="{{ route('admin.users.show', $location->user_id) }}">{{ $location->user->displayName() }}</a>
                                    <div class="cell-sub mono">{{ $location->user->phone }}</div>
                                @else
                                    <span class="cell-sub">Anonymous</span>
                                @endif
                            </td>
                            <td>
                                @if ($location->device)
                                    <a class="cell-main" href="{{ route('admin.devices.show', $location->device_id) }}">{{ $location->device->device_name ?: 'Device #'.$location->device_id }}</a>
                                    <div class="cell-sub mono">{{ \Illuminate\Support\Str::limit($location->device->install_id, 20) }}</div>
                                @else
                                    <span class="cell-sub">—</span>
                                @endif
                            </td>
                            <td><span class="chip">{{ $location->screen ?: 'unknown' }}</span></td>
                            <td class="cell-sub mono">
                                <a href="https://www.openstreetmap.org/?mlat={{ $location->latitude }}&amp;mlon={{ $location->longitude }}#map=16/{{ $location->latitude }}/{{ $location->longitude }}"
                                   target="_blank" rel="noopener">
                                    {{ number_format($location->latitude, 5) }}, {{ number_format($location->longitude, 5) }}
                                </a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="empty">No location pings yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
