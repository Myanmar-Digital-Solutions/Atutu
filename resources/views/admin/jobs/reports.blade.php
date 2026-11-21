@extends('admin.layouts.app')

@section('title', 'Job reports')
@section('heading', 'Jobs')
@section('subheading', 'Posting supply, application demand and hiring outcomes for the selected window')

@section('content')
    @include('admin.jobs.partials.tabs')

    <section class="panel">
        <div class="panel-body">
            <form class="filters" method="GET" action="{{ route('admin.jobs.reports') }}">
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Apply</button>
                <a class="btn btn-muted" href="{{ route('admin.jobs.reports') }}">Last 30 days</a>
                <span class="cell-sub">{{ $from->format('M j, Y') }} – {{ $to->format('M j, Y') }}</span>
            </form>
        </div>
    </section>

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Postings</span>
            <span class="stat-value">{{ number_format($stats['postings']) }}</span>
            <span class="stat-hint">Created in this window</span>
        </div>
        <div class="stat">
            <span class="stat-label">Applications</span>
            <span class="stat-value">{{ number_format($stats['applications']) }}</span>
            <span class="stat-hint">{{ number_format((float) $stats['applications_per_posting'], 1) }} per posting</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Hired</span>
            <span class="stat-value">{{ number_format($stats['hired']) }}</span>
            <span class="stat-hint">{{ $stats['hire_rate'] }}% of applications</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Featured</span>
            <span class="stat-value">{{ number_format($stats['featured']) }}</span>
            <span class="stat-hint">Premium placements</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Employers</span>
            <span class="stat-value">{{ number_format($stats['employers']) }}</span>
            <span class="stat-hint">Published in this window</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Postings per day</h2>
        </div>
        <div class="panel-body">
            @include('admin.partials.chart', ['series' => $postingSeries, 'label' => 'Job postings'])
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Applications per day</h2>
        </div>
        <div class="panel-body">
            @include('admin.partials.chart', ['series' => $applicationSeries, 'label' => 'Job applications'])
        </div>
    </section>

    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:16px;">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Application status</h2>
                <span class="cell-sub">All applications in window</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $statusItems])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Top employers</h2>
                <span class="cell-sub">By applications received</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $employerItems])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Postings by category</h2>
                <span class="cell-sub">Created in window</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $categoryItems])
            </div>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Most applied postings</h2>
            <a class="btn btn-sm" href="{{ route('admin.jobs.postings') }}">All postings</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Job</th>
                        <th>Category</th>
                        <th class="num">Applications</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($topPostings as $job)
                        <tr>
                            <td>
                                <div class="cell-main"><a href="{{ route('admin.jobs.show', $job) }}">{{ $job->title }}</a></div>
                                <div class="cell-sub">{{ $job->company }}</div>
                            </td>
                            <td class="cell-sub">{{ str_replace('_', ' ', ucfirst($job->category)) }}</td>
                            <td class="num">{{ number_format($job->applications_count) }}</td>
                            <td>
                                @if (! $job->is_active)
                                    <span class="badge is-gray">Closed</span>
                                @elseif ($job->expires_at !== null && $job->expires_at->isPast())
                                    <span class="badge is-red">Expired</span>
                                @else
                                    <span class="badge is-green">Open</span>
                                @endif
                            </td>
                            <td><a class="btn btn-sm" href="{{ route('admin.jobs.show', $job) }}">View</a></td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="empty">No postings were created in this window.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
