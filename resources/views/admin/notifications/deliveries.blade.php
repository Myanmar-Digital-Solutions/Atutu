@extends('admin.layouts.app')

@section('title', 'Notification delivery')
@section('heading', 'Notifications')
@section('subheading', 'Channel readiness, device reach and recent delivery failures')

@section('content')
    @include('admin.notifications.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Registered devices</span>
            <span class="stat-value">{{ number_format($stats['devices']) }}</span>
            <span class="stat-hint">Push tokens on file</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Reachable</span>
            <span class="stat-value">{{ number_format($stats['reachable']) }}</span>
            <span class="stat-hint">{{ $stats['reach_rate'] }}% seen in 30 days</span>
        </div>
        <div class="stat {{ $stats['failing'] > 0 ? 'is-red' : '' }}">
            <span class="stat-label">Failing tokens</span>
            <span class="stat-value">{{ number_format($stats['failing']) }}</span>
            <span class="stat-hint">Reported a send error</span>
        </div>
        <div class="stat {{ $stats['mail'] ? 'is-violet' : '' }}">
            <span class="stat-label">Email mirror</span>
            <span class="stat-value">{{ $stats['mail'] ? 'On' : 'Off' }}</span>
            <span class="stat-hint">ATUTU_NOTIFY_MAIL</span>
        </div>
        <div class="stat">
            <span class="stat-label">Push driver</span>
            <span class="stat-value">{{ strtoupper($stats['push_driver']) }}</span>
            <span class="stat-hint">FCM or log</span>
        </div>
        <div class="stat">
            <span class="stat-label">Queue</span>
            <span class="stat-value">{{ $stats['queue'] }}</span>
            <span class="stat-hint">Broadcast driver {{ $stats['broadcast'] }}</span>
        </div>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Delivery channels</h2>
                <a class="btn btn-sm" href="{{ route('admin.system.health') }}">System health</a>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Channel</th>
                            <th>Status</th>
                            <th>Details</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($channels as $channel)
                            <tr>
                                <td class="cell-main">{{ $channel['name'] }}</td>
                                <td>
                                    @php
                                        $tone = match ($channel['status']) {
                                            'active' => 'is-green',
                                            'degraded' => 'is-amber',
                                            'log' => 'is-blue',
                                            default => 'is-gray',
                                        };
                                    @endphp
                                    <span class="badge {{ $tone }}">{{ ucfirst($channel['status']) }}</span>
                                </td>
                                <td class="cell-sub">{{ $channel['detail'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Devices by platform</h2>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $platforms])
            </div>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Notifications sent</h2>
            <span class="cell-sub">Last 14 days</span>
        </div>
        <div class="panel-body">
            @include('admin.partials.chart', ['series' => $series, 'label' => 'Notifications'])
        </div>
    </section>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Recent push failures</h2>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Member</th>
                            <th>Platform</th>
                            <th>Error</th>
                            <th>When</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($failures as $device)
                            <tr>
                                <td>
                                    <div class="cell-main">
                                        @if ($device->user)
                                            <a href="{{ route('admin.users.show', $device->user_id) }}">{{ $device->user->displayName() }}</a>
                                        @else
                                            Deleted member
                                        @endif
                                    </div>
                                    <div class="cell-sub mono">{{ \Illuminate\Support\Str::limit($device->token, 28) }}</div>
                                </td>
                                <td class="cell-sub">{{ ucfirst((string) $device->platform) }}</td>
                                <td class="cell-sub">{{ \Illuminate\Support\Str::limit((string) $device->last_error, 90) }}</td>
                                <td class="cell-sub">{{ $device->last_error_at?->diffForHumans() }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4" class="empty">No push failures have been recorded.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Busiest types (7 days)</h2>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Type</th>
                            <th>Sent</th>
                            <th>Unread</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($volume as $row)
                            <tr>
                                <td class="cell-main mono">{{ $row->type }}</td>
                                <td>{{ number_format((int) $row->total) }}</td>
                                <td>
                                    @if ((int) $row->unread > 0)
                                        <span class="badge is-amber">{{ number_format((int) $row->unread) }}</span>
                                    @else
                                        <span class="badge is-gray">0</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="3" class="empty">No notifications in the last seven days.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>
@endsection
