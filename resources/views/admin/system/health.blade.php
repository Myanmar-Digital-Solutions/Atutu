@extends('admin.layouts.app')

@section('title', 'System health')
@section('heading', 'System health')
@section('subheading', 'Live environment checks, service drivers and recent failed jobs')

@section('content')
    <div class="panel" style="margin-bottom: 16px;">
        <div class="panel-head">
            <h2 class="panel-title">Overall status</h2>
            <div style="display:flex;gap:8px;align-items:center;">
                <span class="cell-sub">Checked {{ \Illuminate\Support\Carbon::parse($checkedAt)->diffForHumans() }} · {{ $environment }}</span>
                <a class="btn btn-sm btn-primary" href="{{ route('admin.system.health') }}">Re-run checks</a>
            </div>
        </div>
        <div class="panel-body">
            @if ($healthy)
                <div class="notice">All monitored services are healthy. Probes reading <code>/api/health</code> receive a 200 response.</div>
            @else
                <div class="notice" style="border-color:#f0b4b4;color:#8a1f1f;">
                    {{ count($failing) }} check(s) failed: {{ implode(', ', $failing) }}. Probes receive a 503 response.
                </div>
            @endif
        </div>
    </div>

    <div class="stat-grid">
        @foreach ($services as $name => $driver)
            <div class="stat">
                <span class="stat-label">{{ ucfirst($name) }}</span>
                <span class="stat-value" style="font-size:16px;">{{ $driver }}</span>
                <span class="stat-hint">Configured driver</span>
            </div>
        @endforeach
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Checks</h2>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Service</th>
                            <th>Result</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($checks as $name => $passed)
                            <tr>
                                <td class="cell-main">{{ ucfirst((string) $name) }}</td>
                                <td>
                                    @if ($passed)
                                        <span class="badge is-green">Healthy</span>
                                    @else
                                        <span class="badge is-red">Failing</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Runtime details</h2>
            </div>
            <div class="panel-body">
                <div class="detail-grid" style="padding: 0;">
                    <div>
                        <div class="detail-label">Queue size</div>
                        <div class="detail-value">{{ ($details['queue_size'] ?? null) === null ? '—' : number_format((int) $details['queue_size']) }}</div>
                    </div>
                    <div>
                        <div class="detail-label">Failed jobs</div>
                        <div class="detail-value">{{ ($details['failed_jobs'] ?? null) === null ? '—' : number_format((int) $details['failed_jobs']) }}</div>
                    </div>
                    <div>
                        <div class="detail-label">Scheduler heartbeat</div>
                        <div class="detail-value">{{ $details['scheduler_last_seen_at'] ?? 'Not reported' }}</div>
                    </div>
                    <div>
                        <div class="detail-label">Environment</div>
                        <div class="detail-value">{{ $environment }}</div>
                    </div>
                </div>
                <div class="notice" style="margin-top:16px;">
                    Probes: <code>GET /api/health</code> returns the same checks as JSON. A 503 means at least one check failed.
                </div>
            </div>
        </section>
    </div>

    <section class="panel" style="margin-bottom: 16px;">
        <div class="panel-head">
            <h2 class="panel-title">Scheduled automation</h2>
            <span class="cell-sub">{{ count($automation) }} registered · next run per command</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Command</th>
                        <th>Schedule</th>
                        <th>Next run</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($automation as $job)
                        <tr>
                            <td class="cell-main mono">{{ $job['command'] }}</td>
                            <td class="cell-sub mono">{{ $job['expression'] }}</td>
                            <td class="cell-sub">{{ $job['next_run_human'] ?? 'Unknown' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="3" class="empty">No scheduled commands are registered.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel" style="margin-bottom: 16px;">
        <div class="panel-head">
            <h2 class="panel-title">Workspace scheduled tasks</h2>
            <span class="cell-sub">{{ count($workspaceTasks) }} task{{ count($workspaceTasks) === 1 ? '' : 's' }} run by <code>workflow:dispatch-scheduled-tasks</code></span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Task</th>
                        <th>Workspace</th>
                        <th>Schedule</th>
                        <th>Next run</th>
                        <th>Last run</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($workspaceTasks as $task)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $task['name'] }}</div>
                                <div class="cell-sub">{{ $task['app'] !== '' ? $task['app'] : '—' }} · #{{ $task['id'] }}{{ $task['is_active'] ? '' : ' · paused' }}</div>
                            </td>
                            <td class="cell-sub">{{ $task['workspace'] ?? 'Unknown workspace' }}</td>
                            <td class="cell-sub mono">{{ $task['schedule'] }}</td>
                            <td class="cell-sub">{{ $task['next_run_human'] ?? 'Not scheduled' }}</td>
                            <td class="cell-sub">{{ $task['last_run_human'] ?? 'Never' }}</td>
                            <td>
                                @php
                                    $taskBadge = match ($task['last_status']) {
                                        'success' => 'is-green',
                                        'failed' => 'is-red',
                                        'skipped' => 'is-amber',
                                        default => 'is-gray',
                                    };
                                @endphp
                                <span class="badge {{ $taskBadge }}">{{ ucfirst($task['last_status']) }}</span>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No workspace has scheduled a task.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Recent failed jobs</h2>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Queue</th>
                        <th>Exception</th>
                        <th>Failed</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($failedJobs as $job)
                        <tr>
                            <td class="cell-sub mono">#{{ $job['id'] }}</td>
                            <td class="cell-sub">{{ $job['queue'] ?: 'default' }}</td>
                            <td class="cell-sub">{{ $job['exception'] ?: 'Unknown error' }}</td>
                            <td class="cell-sub">{{ $job['failed_at'] ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="empty">No failed jobs recorded.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
