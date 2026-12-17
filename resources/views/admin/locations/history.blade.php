@extends('admin.layouts.app')

@section('title', 'Location history')
@section('heading', 'Locations')
@section('subheading', 'Every captured ping, searchable and exportable')

@section('content')
    @include('admin.locations.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Pings</span>
            <span class="stat-value">{{ number_format($stats['pings']) }}</span>
            <span class="stat-hint">All captured locations</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Members</span>
            <span class="stat-value">{{ number_format($stats['users']) }}</span>
            <span class="stat-hint">Accounts recorded</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Devices</span>
            <span class="stat-value">{{ number_format($stats['devices']) }}</span>
            <span class="stat-hint">Tracked installs</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Screens</span>
            <span class="stat-value">{{ number_format($stats['screens']) }}</span>
            <span class="stat-hint">Distinct capture points</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.locations.history') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search member, install or IP">
                <select class="select" name="screen" onchange="this.form.submit()">
                    <option value="all">All screens</option>
                    @foreach ($screens as $option)
                        <option value="{{ $option }}" @selected($screen === $option)>{{ $option }}</option>
                    @endforeach
                </select>
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $screen !== 'all' || request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route('admin.locations.history') }}">Reset</a>
                @endif
            </form>
            <div class="profile-actions">
                <a class="btn btn-sm" href="{{ route('admin.locations.export', request()->query()) }}">Export CSV</a>
                <span class="badge is-gray">{{ number_format($locations->total()) }} pings</span>
            </div>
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
                        <th>Accuracy</th>
                        <th>IP</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($locations as $location)
                        <tr @if ($location->device_id) data-href="{{ route('admin.devices.show', $location->device_id) }}" @endif>
                            <td class="cell-sub">{{ $location->captured_at?->format('M j, Y H:i:s') }}</td>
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
                            <td>
                                @if ($location->device)
                                    <a class="cell-main" href="{{ route('admin.devices.show', $location->device_id) }}">
                                        {{ $location->device->device_name ?: 'Device #'.$location->device_id }}
                                    </a>
                                    <div class="cell-sub mono">{{ \Illuminate\Support\Str::limit($location->device->install_id, 20) }}</div>
                                @else
                                    <span class="cell-sub">—</span>
                                @endif
                            </td>
                            <td><span class="chip">{{ $location->screen ?: 'unknown' }}</span></td>
                            <td class="cell-sub mono">
                                <a href="https://www.openstreetmap.org/?mlat={{ $location->latitude }}&amp;mlon={{ $location->longitude }}#map=16/{{ $location->latitude }}/{{ $location->longitude }}"
                                   target="_blank" rel="noopener">
                                    {{ number_format($location->latitude, 6) }}, {{ number_format($location->longitude, 6) }}
                                </a>
                            </td>
                            <td class="cell-sub">{{ $location->accuracy !== null ? number_format($location->accuracy, 1).' m' : '—' }}</td>
                            <td class="cell-sub mono">{{ $location->ip_address ?: '—' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No location pings match this filter.</td>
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
