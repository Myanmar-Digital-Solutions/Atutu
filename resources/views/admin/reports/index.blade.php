@extends('admin.layouts.app')

@section('title', 'Reports')
@section('heading', 'Reports')
@section('subheading', 'Member-submitted reports across members, messages, moments and conversations')

@section('content')
    @include('admin.reports.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-amber">
            <span class="stat-label">Open</span>
            <span class="stat-value">{{ number_format($counts[\App\Modules\Reports\Models\Report::STATUS_OPEN] ?? 0) }}</span>
            <span class="stat-hint">Awaiting first review</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Reviewing</span>
            <span class="stat-value">{{ number_format($counts[\App\Modules\Reports\Models\Report::STATUS_REVIEWING] ?? 0) }}</span>
            <span class="stat-hint">Being investigated</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Resolved</span>
            <span class="stat-value">{{ number_format($counts[\App\Modules\Reports\Models\Report::STATUS_RESOLVED] ?? 0) }}</span>
            <span class="stat-hint">Action taken</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Dismissed</span>
            <span class="stat-value">{{ number_format($counts[\App\Modules\Reports\Models\Report::STATUS_DISMISSED] ?? 0) }}</span>
            <span class="stat-hint">No action needed</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Reviewed today</span>
            <span class="stat-value">{{ number_format($stats['resolved_today']) }}</span>
            <span class="stat-hint">Resolved or dismissed since midnight</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Avg open age</span>
            <span class="stat-value">{{ number_format($stats['avg_age']) }}h</span>
            <span class="stat-hint">{{ number_format($stats['over_sla']) }} open over 24h</span>
        </div>
        <div class="stat">
            <span class="stat-label">All reports</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">Lifetime reports</span>
        </div>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Reports per day</h2>
                <a class="btn btn-sm" href="{{ route('admin.reports.export', request()->query()) }}">Export CSV</a>
            </div>
            <div class="panel-body">
                @include('admin.partials.chart', ['series' => $series, 'label' => 'Reports'])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Reports by category</h2>
            </div>
            @include('admin.partials.bar-list', ['items' => $categoryBreakdown->map(fn ($total, $category) => ['label' => ucfirst(str_replace('_', ' ', $category)), 'value' => $total, 'tone' => 'is-amber'])->values()->all()])
        </section>
    </div>

    @if ($status !== 'overview')
    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.reports.index') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search report, description or reporter">
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="queue" @selected($status === 'queue')>Queue (open + reviewing)</option>
                    <option value="all" @selected($status === 'all')>All statuses</option>
                    <option value="open" @selected($status === 'open')>Open</option>
                    <option value="reviewing" @selected($status === 'reviewing')>Reviewing</option>
                    <option value="resolved" @selected($status === 'resolved')>Resolved</option>
                    <option value="dismissed" @selected($status === 'dismissed')>Dismissed</option>
                </select>
                <select class="select" name="category" onchange="this.form.submit()">
                    <option value="all" @selected($category === 'all')>All categories</option>
                    @foreach (\App\Modules\Reports\Models\Report::CATEGORIES as $option)
                        <option value="{{ $option }}" @selected($category === $option)>{{ ucfirst($option) }}</option>
                    @endforeach
                </select>
                <select class="select" name="target_type" onchange="this.form.submit()">
                    <option value="all" @selected($targetType === 'all')>All targets</option>
                    @foreach ($targetTypes as $name => $class)
                        <option value="{{ $name }}" @selected($targetType === $name)>{{ $name }}</option>
                    @endforeach
                </select>
                <select class="select" name="sort" onchange="this.form.submit()">
                    <option value="newest" @selected($sort === 'newest')>Newest first</option>
                    <option value="oldest" @selected($sort === 'oldest')>Oldest first</option>
                </select>
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $status !== 'queue' || $category !== 'all' || $targetType !== 'all' || request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route('admin.reports.index') }}">Reset</a>
                @endif
            </form>
            <span class="badge is-gray">{{ number_format($reports->total()) }} reports</span>
        </div>

        <form method="POST" action="{{ route('admin.reports.bulk') }}" id="reports-bulk">
            @csrf
            <div class="bulk-bar">
                <select class="select" name="action" required>
                    <option value="reviewing">Mark reviewing</option>
                    <option value="resolve">Resolve selected</option>
                    <option value="dismiss">Dismiss selected</option>
                </select>
                <button class="btn btn-sm btn-primary" type="submit" onclick="return confirm('Apply this action to the selected reports?');">Apply to selected</button>
                <span class="help">Only open and reviewing reports are changed.</span>
            </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th class="check-cell"><input type="checkbox" id="reports-check-all" aria-label="Select all reports"></th>
                        <th>Report</th>
                        <th>Target</th>
                        <th>Reporter</th>
                        <th>Status</th>
                        <th>Submitted</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($reports as $report)
                        <tr>
                            <td class="check-cell"><input type="checkbox" name="ids[]" value="{{ $report->id }}" aria-label="Select report {{ $report->id }}"></td>
                            <td>
                                <div class="cell-main"><a href="{{ route('admin.reports.show', $report) }}">#{{ $report->id }}</a> · {{ ucfirst($report->category) }}</div>
                                <div class="cell-sub">{{ \Illuminate\Support\Str::limit($report->description ?: 'No description', 80) }}</div>
                            </td>
                            <td class="cell-sub">{{ class_basename($report->reportable_type) }} #{{ $report->reportable_id }}</td>
                            <td class="cell-sub">{{ $report->reporter?->displayName() ?? 'Deleted member' }}</td>
                            <td>
                                <span class="badge {{ $report->status === 'resolved' ? 'is-green' : ($report->status === 'dismissed' ? 'is-violet' : ($report->status === 'reviewing' ? 'is-blue' : 'is-amber')) }}">
                                    {{ ucfirst($report->status) }}
                                </span>
                            </td>
                            <td class="cell-sub">{{ $report->created_at?->format('M j, Y H:i') }}</td>
                            <td><a class="btn btn-sm" href="{{ route('admin.reports.show', $report) }}">Review</a></td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No reports match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        </form>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $reports])
        </div>
    </section>
    @endif

    <script>
        (function () {
            var all = document.getElementById('reports-check-all');
            if (!all) { return; }
            all.addEventListener('change', function () {
                document.querySelectorAll('#reports-bulk input[name="ids[]"]').forEach(function (box) {
                    box.checked = all.checked;
                });
            });
        })();
    </script>
@endsection
