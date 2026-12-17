@extends('admin.layouts.app')

@section('title', 'Audit log')
@section('heading', 'Audit log')
@section('subheading', 'Every privileged action with actor, request id and redacted metadata')

@section('content')
    @include('admin.audit.partials.tabs')

    @if (in_array($tab, ['overview', 'all'], true))
        <div class="stat-grid">
            <div class="stat is-blue">
                <span class="stat-label">Total events</span>
                <span class="stat-value">{{ number_format($stats['total']) }}</span>
                <span class="stat-hint">Every recorded action</span>
            </div>
            <div class="stat is-green">
                <span class="stat-label">Today</span>
                <span class="stat-value">{{ number_format($stats['today']) }}</span>
                <span class="stat-hint">Events since midnight</span>
            </div>
            <div class="stat is-violet">
                <span class="stat-label">Admin actions</span>
                <span class="stat-value">{{ number_format($stats['admin']) }}</span>
                <span class="stat-hint">Console mutations on record</span>
            </div>
            <div class="stat is-amber">
                <span class="stat-label">Active actors</span>
                <span class="stat-value">{{ number_format($stats['actors']) }}</span>
                <span class="stat-hint">Distinct accounts logged</span>
            </div>
        </div>
    @endif

    @if ($tab === 'overview')
        <div class="grid-2">
            <section class="panel">
                <div class="panel-head">
                    <h2 class="panel-title">Events per day</h2>
                    <a class="btn btn-sm" href="{{ route('admin.audit.index', ['tab' => 'all']) }}">All events</a>
                </div>
                <div class="panel-body">
                    @include('admin.partials.chart', ['series' => $series, 'label' => 'Audit events'])
                </div>
            </section>

            <section class="panel">
                <div class="panel-head">
                    <h2 class="panel-title">Busiest actions</h2>
                    <a class="btn btn-sm" href="{{ route('admin.audit.index', ['tab' => 'all']) }}">Browse</a>
                </div>
                @include('admin.partials.bar-list', ['items' => collect($topActions)->map(fn ($total, $action) => ['label' => $action, 'value' => (int) $total, 'tone' => 'is-blue'])->values()->all()])
            </section>
        </div>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Latest events</h2>
                <a class="btn btn-sm" href="{{ route('admin.audit.index', ['tab' => 'all']) }}">View all</a>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>When</th>
                            <th>Actor</th>
                            <th>Action</th>
                            <th>Subject</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($logs->take(10) as $log)
                            <tr data-record="{{ route('admin.records.show', ['audit-log', $log->id]) }}">
                                <td class="cell-sub">{{ $log->created_at?->format('M j, Y H:i:s') }}</td>
                                <td>
                                    @if ($log->actor)
                                        <a class="cell-main" href="{{ route('admin.users.show', $log->actor) }}">{{ $log->actor->displayName() }}</a>
                                        <div class="cell-sub">#{{ $log->actor_id }}</div>
                                    @else
                                        <span class="cell-sub">System</span>
                                    @endif
                                </td>
                                <td><span class="badge is-blue">{{ $log->action }}</span></td>
                                <td class="cell-sub">
                                    @if ($log->subject_type)
                                        {{ class_basename($log->subject_type) }} #{{ $log->subject_id }}
                                    @else
                                        —
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4" class="empty">No audit events recorded yet.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    @else
    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.audit.index') }}">
                <input type="hidden" name="tab" value="{{ $tab }}">
                <input class="input" type="search" name="q" value="{{ $search ?? '' }}" placeholder="Search action, IP or request id">
                <select class="select" name="action" onchange="this.form.submit()">
                    <option value="">All actions</option>
                    @foreach ($actions as $option)
                        <option value="{{ $option }}" @selected(($action ?? '') === $option)>{{ $option }}</option>
                    @endforeach
                </select>
                <input class="input" type="number" name="actor" value="{{ $actor ?? '' }}" placeholder="Actor id" style="max-width: 120px;">
                <input class="input" type="date" name="from" value="{{ request('from') }}">
                <input class="input" type="date" name="to" value="{{ request('to') }}">
                <button class="btn" type="submit">Filter</button>
                @if (($search ?? '') !== '' || ($action ?? '') !== '' || $actor || request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route('admin.audit.index', ['tab' => $tab]) }}">Reset</a>
                @endif
            </form>
            <span class="badge is-gray">{{ number_format($logs->total()) }} entries</span>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>When</th>
                        <th>Actor</th>
                        <th>Action</th>
                        <th>Subject</th>
                        <th>Request</th>
                        <th>Metadata</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($logs as $log)
                        <tr data-record="{{ route('admin.records.show', ['audit-log', $log->id]) }}">
                            <td class="cell-sub">{{ $log->created_at?->format('M j, Y H:i:s') }}</td>
                            <td>
                                @if ($log->actor)
                                    <a class="cell-main" href="{{ route('admin.users.show', $log->actor) }}">
                                        {{ $log->actor->displayName() }}
                                    </a>
                                    <div class="cell-sub">#{{ $log->actor_id }}</div>
                                @else
                                    <span class="cell-sub">System</span>
                                @endif
                            </td>
                            <td><span class="badge is-blue">{{ $log->action }}</span></td>
                            <td class="cell-sub">
                                @if ($log->subject_type)
                                    {{ class_basename($log->subject_type) }} #{{ $log->subject_id }}
                                @else
                                    —
                                @endif
                            </td>
                            <td class="cell-sub mono">
                                {{ $log->ip_address ?: '—' }}
                                @if ($log->request_id)
                                    <div>{{ \Illuminate\Support\Str::limit($log->request_id, 22) }}</div>
                                @endif
                            </td>
                            <td class="cell-sub">
                                @if ($log->metadata)
                                    <span class="mono" title="{{ json_encode($log->metadata, JSON_UNESCAPED_SLASHES) }}">{{ \Illuminate\Support\Str::limit(json_encode($log->metadata, JSON_UNESCAPED_SLASHES), 90) }}</span>
                                @else
                                    —
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No audit entries match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $logs])
        </div>
    </section>
    @endif
@endsection
