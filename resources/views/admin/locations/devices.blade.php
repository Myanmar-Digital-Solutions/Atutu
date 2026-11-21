@extends('admin.layouts.app')

@section('title', 'Location devices')
@section('heading', 'Locations')
@section('subheading', 'Latest known location for each install')

@section('content')
    @include('admin.locations.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Tracked devices</span>
            <span class="stat-value">{{ number_format($stats['devices']) }}</span>
            <span class="stat-hint">Devices with a known location</span>
        </div>
        <div class="stat">
            <span class="stat-label">Pings</span>
            <span class="stat-value">{{ number_format($stats['pings']) }}</span>
            <span class="stat-hint">All captured locations</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Members</span>
            <span class="stat-value">{{ number_format($stats['users']) }}</span>
            <span class="stat-hint">Accounts seen on devices</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Screens</span>
            <span class="stat-value">{{ number_format($stats['screens']) }}</span>
            <span class="stat-hint">Distinct capture points</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.locations.devices') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search device, install or member">
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route('admin.locations.devices') }}">Reset</a>
                @endif
            </form>
            <div class="profile-actions">
                <a class="btn btn-sm" href="{{ route('admin.locations.export', request()->query()) }}">Export CSV</a>
                <span class="badge is-gray">{{ number_format($locations->total()) }} devices</span>
            </div>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Device</th>
                        <th>Owner</th>
                        <th>Last screen</th>
                        <th>Location</th>
                        <th>Accuracy</th>
                        <th>Captured</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($locations as $location)
                        <tr>
                            <td>
                                @if ($location->device)
                                    <a class="cell-main" href="{{ route('admin.devices.show', $location->device_id) }}">
                                        {{ $location->device->device_name ?: 'Device #'.$location->device_id }}
                                    </a>
                                    <div class="cell-sub mono">{{ \Illuminate\Support\Str::limit($location->device->install_id, 20) }}</div>
                                @else
                                    <span class="cell-sub">Device #{{ $location->device_id }}</span>
                                @endif
                            </td>
                            <td>
                                @if ($location->user)
                                    <div class="user-cell">
                                        <x-admin-avatar :user="$location->user" size="sm" />
                                        <div>
                                            <div class="cell-main">
                                                <a href="{{ route('admin.users.show', $location->user_id) }}">{{ $location->user->displayName() }}</a>
                                            </div>
                                            <div class="cell-sub mono">{{ $location->user->phone }}</div>
                                        </div>
                                    </div>
                                @else
                                    <span class="cell-sub">Anonymous</span>
                                @endif
                            </td>
                            <td><span class="chip">{{ $location->screen ?: 'unknown' }}</span></td>
                            <td class="cell-sub mono">
                                <a href="https://www.openstreetmap.org/?mlat={{ $location->latitude }}&amp;mlon={{ $location->longitude }}#map=16/{{ $location->latitude }}/{{ $location->longitude }}"
                                   target="_blank" rel="noopener">
                                    {{ number_format($location->latitude, 5) }}, {{ number_format($location->longitude, 5) }}
                                </a>
                            </td>
                            <td class="cell-sub">{{ $location->accuracy !== null ? number_format($location->accuracy, 1).' m' : '—' }}</td>
                            <td class="cell-sub">{{ $location->captured_at?->diffForHumans() }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No device locations in this window.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $locations])
        </div>
    </section>
@endsection
