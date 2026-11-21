@extends('admin.layouts.app')

@section('title', 'Trade audit trail')
@section('heading', 'Trade')
@section('subheading', 'Hash-chained audit events for tenders, orders and agreements')

@section('content')
    @include('admin.trades.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Total events</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">Across every trade subject</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Today</span>
            <span class="stat-value">{{ number_format($stats['today']) }}</span>
            <span class="stat-hint">Since midnight</span>
        </div>
        <div class="stat">
            <span class="stat-label">System events</span>
            <span class="stat-value">{{ number_format($stats['system']) }}</span>
            <span class="stat-hint">Scheduled or system actions</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.trades.audit') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search action, reason or subject type">
                <select class="select" name="subject_type" onchange="this.form.submit()">
                    <option value="all" @selected($subjectType === 'all')>All subjects</option>
                    @foreach ($subjectTypes as $option)
                        <option value="{{ $option }}" @selected($subjectType === $option)>
                            {{ class_basename($option) }}
                        </option>
                    @endforeach
                </select>
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $subjectType !== 'all')
                    <a class="btn btn-muted" href="{{ route('admin.trades.audit') }}">Reset</a>
                @endif
            </form>
            <span class="badge is-gray">{{ number_format($events->total()) }} events</span>
            <a class="btn" href="{{ route('admin.trades.audit.export', request()->only(['q', 'subject_type'])) }}">Export CSV</a>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>When</th>
                        <th>Subject</th>
                        <th>Action</th>
                        <th>Actor</th>
                        <th>Status</th>
                        <th>Hash</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($events as $event)
                        <tr>
                            <td class="cell-sub">{{ $event->id }}</td>
                            <td class="cell-sub">{{ optional($event->created_at)->format('M j, Y H:i:s') ?? '—' }}</td>
                            <td>
                                <div class="cell-main">{{ class_basename($event->subject_type) }}</div>
                                <div class="cell-sub">#{{ $event->subject_id }}{{ $event->organization ? ' · '.$event->organization->name : '' }}</div>
                            </td>
                            <td>
                                <div class="cell-main">{{ $event->action }}</div>
                                @if ($event->reason)
                                    <div class="cell-sub">{{ \Illuminate\Support\Str::limit($event->reason, 80) }}</div>
                                @endif
                            </td>
                            <td class="cell-sub">
                                <div>{{ $event->actor?->displayName() ?? 'System' }}</div>
                                <div>{{ $event->actor_role ?? '—' }}</div>
                            </td>
                            <td class="cell-sub">
                                @if ($event->from_status || $event->to_status)
                                    {{ $event->from_status ?? '—' }} &rarr; {{ $event->to_status ?? '—' }}
                                @else
                                    —
                                @endif
                            </td>
                            <td class="cell-sub" title="{{ $event->hash }}">
                                <code>{{ substr((string) $event->hash, 0, 12) }}</code>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No audit events match this filter.</td>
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
