@extends('admin.layouts.app')

@section('title', 'Device')
@section('heading', 'Devices')
@section('subheading')
    {{ $device->device_name ?: 'Device #'.$device->id }} · {{ $device->platform }} install · first seen {{ $device->first_seen_at?->format('M j, Y') ?? 'unknown' }}
@endsection

@section('content')
    @include('admin.devices.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Events</span>
            <span class="stat-value">{{ number_format($events->total()) }}</span>
            <span class="stat-hint">{{ number_format($counts->count()) }} event types</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Owner</span>
            <span class="stat-value">{{ $device->user_id ? 'Claimed' : 'Anonymous' }}</span>
            <span class="stat-hint">{{ $device->user?->displayName() ?? 'No linked account' }}</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Last seen</span>
            <span class="stat-value">{{ $device->last_seen_at?->diffForHumans(short: true) ?? 'Never' }}</span>
            <span class="stat-hint">First seen {{ $device->first_seen_at?->format('M j, Y') ?? 'unknown' }}</span>
        </div>
        <div class="stat {{ $device->uninstalled_at ? 'is-red' : 'is-amber' }}">
            <span class="stat-label">Push token</span>
            <span class="stat-value">{{ $device->hasPushToken() ? 'Registered' : 'Missing' }}</span>
            <span class="stat-hint">{{ $device->uninstalled_at ? 'Uninstalled '.$device->uninstalled_at->format('M j, Y') : ucfirst($device->platform).' install' }}</span>
        </div>
    </div>

    <section class="panel">
        <div class="profile">
            <div class="profile-id">
                <div>
                    <div class="profile-name">
                        {{ $device->device_name ?: 'Unnamed device' }}
                        @if ($device->uninstalled_at)
                            <span class="badge is-red">Uninstalled</span>
                        @elseif ($device->user_id)
                            <span class="badge is-green">Claimed</span>
                        @else
                            <span class="badge is-amber">Anonymous</span>
                        @endif
                    </div>
                    <div class="profile-sub mono">{{ $device->install_id }}</div>
                </div>
            </div>
            <div class="profile-actions">
                <a class="btn" href="{{ route('admin.locations.index', ['q' => $device->install_id]) }}">Location history</a>
                <a class="btn" href="{{ route('admin.devices.index') }}">Back to devices</a>
                @if ($device->user)
                    <a class="btn" href="{{ route('admin.users.show', $device->user_id) }}">View owner</a>
                @endif
            </div>
        </div>

        <div class="detail-grid">
            <div>
                <div class="detail-label">Owner</div>
                <div class="detail-value">
                    @if ($device->user)
                        <a href="{{ route('admin.users.show', $device->user_id) }}">{{ $device->user->displayName() }}</a>
                    @else
                        Not claimed
                    @endif
                </div>
            </div>
            <div>
                <div class="detail-label">Platform</div>
                <div class="detail-value">{{ $device->platform }}{{ $device->is_tablet ? ' · tablet' : '' }}</div>
            </div>
            <div>
                <div class="detail-label">Device model</div>
                <div class="detail-value">{{ $device->manufacturer ? $device->manufacturer.' ' : '' }}{{ $device->device_model ?: '—' }}</div>
            </div>
            <div>
                <div class="detail-label">App version</div>
                <div class="detail-value">{{ $device->app_version ?: '—' }}{{ $device->app_build ? ' ('.$device->app_build.')' : '' }}</div>
            </div>
            <div>
                <div class="detail-label">OS version</div>
                <div class="detail-value">{{ $device->os_version ?: '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Locale / timezone</div>
                <div class="detail-value">{{ $device->locale ?: '—' }} · {{ $device->timezone ?: '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Last login</div>
                <div class="detail-value">{{ $device->last_login_at?->format('M j, Y H:i') ?? 'Never' }}</div>
            </div>
            <div>
                <div class="detail-label">Last seen</div>
                <div class="detail-value">{{ $device->last_seen_at?->format('M j, Y H:i') ?? 'Never' }}</div>
            </div>
            <div>
                <div class="detail-label">First seen</div>
                <div class="detail-value">{{ $device->first_seen_at?->format('M j, Y H:i') ?? '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Install location</div>
                <div class="detail-value mono">
                    @if ($device->installLocation)
                        {{ number_format($device->installLocation->latitude, 5) }}, {{ number_format($device->installLocation->longitude, 5) }}
                        <div class="cell-sub">{{ $device->installLocation->captured_at?->format('M j, Y H:i') }}</div>
                    @else
                        Not captured
                    @endif
                </div>
            </div>
            <div>
                <div class="detail-label">Location pings</div>
                <div class="detail-value">
                    {{ number_format($locationStats['total']) }}
                    @if ($locationStats['latest'])
                        <div class="cell-sub">last {{ $locationStats['latest']->captured_at?->diffForHumans() }}</div>
                    @endif
                </div>
            </div>
            <div>
                <div class="detail-label">Push token</div>
                <div class="detail-value">{{ $device->hasPushToken() ? 'Registered' : 'Not registered' }}</div>
            </div>
            <div>
                <div class="detail-label">IP address</div>
                <div class="detail-value mono">{{ $device->ip_address ?: '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Uninstalled</div>
                <div class="detail-value">{{ $device->uninstalled_at?->format('M j, Y H:i') ?? '—' }}</div>
            </div>
        </div>

        @if ($device->user_agent)
            <div style="padding: 0 22px 20px;">
                <div class="detail-label">User agent</div>
                <div class="cell-sub mono" style="margin-top: 4px;">{{ $device->user_agent }}</div>
            </div>
        @endif
    </section>

    @if ($counts->isNotEmpty())
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Event breakdown</h2>
            </div>
            <div class="panel-body">
                <div class="chips">
                    @foreach ($counts as $name => $total)
                        <span class="chip">{{ $name }} <strong>{{ number_format($total) }}</strong></span>
                    @endforeach
                </div>
            </div>
        </section>
    @endif

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.devices.show', $device) }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search event or IP">
                <select class="select" name="event" onchange="this.form.submit()">
                    <option value="all">All events</option>
                    @foreach ($counts as $name => $total)
                        <option value="{{ $name }}" @selected($eventName === $name)>{{ $name }}</option>
                    @endforeach
                </select>
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $eventName !== 'all' || $from || $to)
                    <a class="btn btn-muted" href="{{ route('admin.devices.show', $device) }}">Reset</a>
                @endif
            </form>
            <span class="badge is-gray">{{ number_format($events->total()) }} events</span>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Event</th>
                        <th>Properties</th>
                        <th>IP</th>
                        <th>Occurred</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($events as $event)
                        <tr>
                            <td class="cell-main">{{ $event->name }}</td>
                            <td class="cell-sub mono">
                                {{ $event->properties ? \Illuminate\Support\Str::limit(json_encode($event->properties), 120) : '—' }}
                            </td>
                            <td class="cell-sub mono">{{ $event->ip_address ?: '—' }}</td>
                            <td class="cell-sub">{{ $event->occurred_at?->format('M j, Y H:i:s') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="empty">No events recorded for this install.</td>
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
