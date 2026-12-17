@extends('admin.layouts.app')

@section('title', 'Devices')
@section('heading', 'Devices')
@section('subheading', 'Install base, ownership and app usage at a glance')

@section('content')
    @include('admin.devices.partials.tabs')
    @include('admin.devices.partials.stats')

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">New installs</h2>
            <form class="filters" method="GET" action="{{ route('admin.devices.index') }}">
                @include('admin.partials.date-filter')
                <button class="btn btn-sm" type="submit">Apply</button>
                <a class="btn btn-sm" href="{{ route('admin.devices.export', request()->query()) }}">Export CSV</a>
                @if (request('from') || request('to'))
                    <a class="btn btn-sm btn-muted" href="{{ route('admin.devices.index') }}">Reset</a>
                @endif
            </form>
        </div>
        <div class="panel-body">
            @include('admin.partials.chart', ['series' => $series, 'label' => 'Installs'])
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Latest installs</h2>
            <div style="display:flex;gap:8px;">
                <a class="btn btn-sm" href="{{ route('admin.devices.installs') }}">All installs</a>
                <a class="btn btn-sm" href="{{ route('admin.devices.events') }}">Events</a>
            </div>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Install</th>
                        <th>Owner</th>
                        <th>Platform</th>
                        <th>App / OS</th>
                        <th>Last seen</th>
                        <th class="num">Events</th>
                        <th>State</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($recentDevices as $device)
                        <tr data-href="{{ route('admin.devices.show', $device) }}">
                            <td>
                                <div class="cell-main">
                                    <a href="{{ route('admin.devices.show', $device) }}">{{ $device->device_name ?: 'Device #'.$device->id }}</a>
                                </div>
                                <div class="cell-sub mono">{{ \Illuminate\Support\Str::limit($device->install_id, 22) }}</div>
                            </td>
                            <td>
                                @if ($device->user)
                                    <div class="user-cell">
                                        <x-admin-avatar :user="$device->user" size="sm" />
                                        <div>
                                            <div class="cell-main"><a href="{{ route('admin.users.show', $device->user_id) }}">{{ $device->user->displayName() }}</a></div>
                                            <div class="cell-sub mono">{{ $device->user->phone }}</div>
                                        </div>
                                    </div>
                                @else
                                    <span class="cell-sub">Anonymous</span>
                                @endif
                            </td>
                            <td><span class="badge is-blue">{{ $device->platform }}</span></td>
                            <td class="cell-sub">
                                {{ $device->app_version ? 'v'.$device->app_version : '—' }}
                                <div style="margin-top: 1px;">{{ $device->os_version ?: 'unknown OS' }}</div>
                            </td>
                            <td class="cell-sub">{{ $device->last_seen_at?->diffForHumans() ?? 'Never' }}</td>
                            <td class="num">{{ number_format($device->events_count) }}</td>
                            <td>
                                @if ($device->uninstalled_at)
                                    <span class="badge is-red">Uninstalled</span>
                                @elseif ($device->user_id)
                                    <span class="badge is-green">Claimed</span>
                                @else
                                    <span class="badge is-amber">Anonymous</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No installs recorded yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Top app versions</h2>
                <a class="btn btn-sm" href="{{ route('admin.devices.installs') }}">Browse installs</a>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Version</th>
                            <th class="num">Installs</th>
                            <th class="num">Share</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($topVersions as $entry)
                            <tr>
                                <td class="cell-main">v{{ $entry->app_version }}</td>
                                <td class="num">{{ number_format($entry->total) }}</td>
                                <td class="num">{{ $stats['total'] > 0 ? number_format(($entry->total / $stats['total']) * 100, 1) : '0.0' }}%</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="3" class="empty">No app versions reported yet.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Top events · 7 days</h2>
                <a class="btn btn-sm" href="{{ route('admin.devices.events') }}">All events</a>
            </div>
            <div class="panel-body">
                @if ($eventNames->isEmpty())
                    <p class="cell-sub">No events recorded in the last week.</p>
                @else
                    <div class="chips">
                        @foreach ($eventNames as $entry)
                            <span class="chip">{{ $entry->name }} <strong>{{ number_format($entry->total) }}</strong></span>
                        @endforeach
                    </div>
                @endif
            </div>
        </section>
    </div>
@endsection
