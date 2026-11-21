@extends('admin.layouts.app')

@section('title', 'Moment reports')
@section('heading', 'Moments')
@section('subheading', 'Friends-only posts, audiences and moderation')

@section('content')
    @include('admin.moments.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-amber">
            <span class="stat-label">In queue</span>
            <span class="stat-value">{{ number_format($stats['queue']) }}</span>
            <span class="stat-hint">Open or under review</span>
        </div>
        <div class="stat">
            <span class="stat-label">Open</span>
            <span class="stat-value">{{ number_format($stats['open']) }}</span>
            <span class="stat-hint">Awaiting triage</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Reviewing</span>
            <span class="stat-value">{{ number_format($stats['reviewing']) }}</span>
            <span class="stat-hint">Investigation in progress</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Resolved</span>
            <span class="stat-value">{{ number_format($stats['resolved']) }}</span>
            <span class="stat-hint">Action taken</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Dismissed</span>
            <span class="stat-value">{{ number_format($stats['dismissed']) }}</span>
            <span class="stat-hint">No action needed</span>
        </div>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Reports per day</h2>
            </div>
            <div class="panel-body">
                @include('admin.partials.chart', ['series' => $series, 'label' => 'Moment reports'])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">By category</h2>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $categoryItems])
            </div>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.moments.reports') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search report, reporter or moment ID">
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="queue" @selected($status === 'queue')>Queue</option>
                    <option value="all" @selected($status === 'all')>All statuses</option>
                    @foreach (\App\Modules\Reports\Models\Report::STATUSES as $option)
                        <option value="{{ $option }}" @selected($status === $option)>{{ ucfirst($option) }}</option>
                    @endforeach
                </select>
                <select class="select" name="category" onchange="this.form.submit()">
                    <option value="all" @selected($category === 'all')>All categories</option>
                    @foreach (\App\Modules\Reports\Models\Report::CATEGORIES as $option)
                        <option value="{{ $option }}" @selected($category === $option)>{{ ucfirst(str_replace('_', ' ', $option)) }}</option>
                    @endforeach
                </select>
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $status !== 'queue' || $category !== 'all' || request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route('admin.moments.reports') }}">Reset</a>
                @endif
            </form>
            <span class="badge is-gray">{{ number_format($reports->total()) }} reports</span>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Report</th>
                        <th>Moment</th>
                        <th>Reporter</th>
                        <th>Category</th>
                        <th>Status</th>
                        <th>Submitted</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($reports as $report)
                        <tr>
                            <td>
                                <a class="cell-main" href="{{ route('admin.reports.show', $report) }}">#{{ $report->id }}</a>
                                @if ($report->description)
                                    <div class="cell-sub">{{ \Illuminate\Support\Str::limit($report->description, 60) }}</div>
                                @endif
                            </td>
                            <td>
                                @if ($report->reportable !== null)
                                    <a class="cell-main" href="{{ route('admin.moments.show', $report->reportable_id) }}">Moment #{{ $report->reportable_id }}</a>
                                    <div class="cell-sub">{{ \Illuminate\Support\Str::limit($report->reportable->body ?: '[media only]', 50) }}</div>
                                @else
                                    <span class="cell-sub">Deleted moment #{{ $report->reportable_id }}</span>
                                @endif
                            </td>
                            <td class="cell-sub">{{ $report->reporter?->displayName() ?? 'Deleted member' }}</td>
                            <td class="cell-sub">{{ ucfirst(str_replace('_', ' ', $report->category)) }}</td>
                            <td>
                                <span class="badge {{ $report->status === 'resolved' ? 'is-green' : ($report->status === 'dismissed' ? 'is-violet' : 'is-amber') }}">
                                    {{ ucfirst($report->status) }}
                                </span>
                            </td>
                            <td class="cell-sub">{{ $report->created_at?->format('M j, Y H:i') }}</td>
                            <td><a class="btn btn-sm" href="{{ route('admin.reports.show', $report) }}">Open</a></td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No reports match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $reports])
        </div>
    </section>
@endsection
