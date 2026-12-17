@extends('admin.layouts.app')

@section('title', $config['title'])
@section('heading', 'Devices')
@section('subheading', $config['heading'].' · '.$config['subheading'])

@section('content')
    @include('admin.devices.partials.tabs')
    @include('admin.devices.partials.stats')

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route($config['route']) }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search install, device or member">
                <select class="select" name="platform" onchange="this.form.submit()">
                    <option value="all" @selected($platform === 'all')>All platforms</option>
                    <option value="android" @selected($platform === 'android')>Android</option>
                    <option value="ios" @selected($platform === 'ios')>iOS</option>
                    <option value="web" @selected($platform === 'web')>Web</option>
                </select>
                <select class="select" name="version" onchange="this.form.submit()">
                    <option value="">Any app version</option>
                    @foreach ($versions as $option)
                        <option value="{{ $option }}" @selected($version === $option)>{{ $option }}</option>
                    @endforeach
                </select>
                <select class="select" name="sort" onchange="this.form.submit()">
                    <option value="last_seen" @selected($sort === 'last_seen')>Recently seen</option>
                    <option value="newest" @selected($sort === 'newest')>Newest installs</option>
                    <option value="oldest" @selected($sort === 'oldest')>Oldest first</option>
                    <option value="events" @selected($sort === 'events')>Most events</option>
                </select>
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $platform !== 'all' || $version !== '' || request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route($config['route']) }}">Reset</a>
                @endif
            </form>
            <div style="display:flex;gap:8px;align-items:center;">
                <span class="badge is-gray">{{ number_format($devices->total()) }} devices</span>
                <a class="btn btn-sm" href="{{ route('admin.devices.export', array_merge(request()->query(), ['state' => $config['state']])) }}">Export CSV</a>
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
                        <th>Installed</th>
                        @include('admin.partials.sort-header', ['key' => 'last_seen', 'label' => 'Last seen', 'current' => $sort])
                        @include('admin.partials.sort-header', ['key' => 'events', 'label' => 'Events', 'current' => $sort, 'numeric' => true])
                        <th>State</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($devices as $device)
                        <tr data-href="{{ route('admin.devices.show', $device) }}">
                            <td>
                                <div class="cell-main">
                                    <a href="{{ route('admin.devices.show', $device) }}">{{ $device->device_name ?: 'Device #'.$device->id }}</a>
                                </div>
                                <div class="cell-sub mono">{{ \Illuminate\Support\Str::limit($device->install_id, 22) }}</div>
                                @if ($device->installLocation)
                                    <div class="cell-sub mono">{{ number_format($device->installLocation->latitude, 4) }}, {{ number_format($device->installLocation->longitude, 4) }}</div>
                                @endif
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
                            <td class="cell-sub">
                                {{ $device->first_seen_at?->format('M j, Y') ?? '—' }}
                                <div style="margin-top: 1px;">{{ $device->first_seen_at?->diffForHumans(short: true) }}</div>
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
                            <td colspan="8" class="empty">No devices match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $devices])
        </div>
    </section>
@endsection
