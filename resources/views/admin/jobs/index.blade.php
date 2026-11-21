@extends('admin.layouts.app')

@section('title', 'Jobs')
@section('heading', 'Jobs')
@section('subheading', 'Job board overview, postings and applications')

@section('content')
    @include('admin.jobs.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Postings</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">All time</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Open</span>
            <span class="stat-value">{{ number_format($stats['open']) }}</span>
            <span class="stat-hint">Accepting applications</span>
        </div>
        <div class="stat is-gray">
            <span class="stat-label">Expired</span>
            <span class="stat-value">{{ number_format($stats['expired']) }}</span>
            <span class="stat-hint">Past the closing date</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Featured</span>
            <span class="stat-value">{{ number_format($stats['featured']) }}</span>
            <span class="stat-hint">Pinned in the app</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Applications</span>
            <span class="stat-value">{{ number_format($stats['applications']) }}</span>
            <span class="stat-hint">{{ number_format($stats['pending_applications']) }} awaiting review</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Employers</span>
            <span class="stat-value">{{ number_format($stats['employers']) }}</span>
            <span class="stat-hint">{{ number_format($stats['hired']) }} hires recorded</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Postings per day</h2>
            <div class="profile-actions">
                <a class="btn btn-sm" href="{{ route('admin.jobs.postings') }}">All postings</a>
                <a class="btn btn-sm" href="{{ route('admin.jobs.applications.index') }}">All applications</a>
                <a class="btn btn-sm" href="{{ route('admin.jobs.export', request()->query()) }}">Export CSV</a>
            </div>
        </div>
        <div class="panel-body">
            @include('admin.partials.chart', ['series' => $series, 'label' => 'Job postings'])
        </div>
    </section>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Recent postings</h2>
                <a class="btn btn-sm" href="{{ route('admin.jobs.postings') }}">View all</a>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Job</th>
                            <th class="num">Applications</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($recentJobs as $job)
                            <tr>
                                <td>
                                    <div class="cell-main"><a href="{{ route('admin.jobs.show', $job) }}">{{ $job->title }}</a></div>
                                    <div class="cell-sub">{{ $job->company }}{{ $job->business ? ' · via '.$job->business->name : '' }}{{ $job->employer ? ' · '.$job->employer->displayName() : '' }}</div>
                                </td>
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
                            </tr>
                        @empty
                            <tr>
                                <td colspan="3" class="empty">No job postings yet.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Awaiting review</h2>
                <a class="btn btn-sm" href="{{ route('admin.jobs.applications.index', ['status' => \App\Modules\Jobs\Models\JobApplication::STATUS_SUBMITTED]) }}">Review queue</a>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Applicant</th>
                            <th>Job</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($pendingApplications as $application)
                            <tr>
                                <td>
                                    @if ($application->user)
                                        <div class="cell-main"><a href="{{ route('admin.users.show', $application->user_id) }}">{{ $application->user->displayName() }}</a></div>
                                        <div class="cell-sub">{{ $application->user->email }}</div>
                                    @else
                                        <span class="badge is-gray">Deleted member</span>
                                    @endif
                                </td>
                                <td>
                                    @if ($application->job)
                                        <div class="cell-main"><a href="{{ route('admin.jobs.show', $application->job) }}">{{ $application->job->title }}</a></div>
                                        <div class="cell-sub">{{ $application->job->company }}</div>
                                    @else
                                        <span class="badge is-gray">Deleted posting</span>
                                    @endif
                                </td>
                                <td><span class="badge {{ $application->status === \App\Modules\Jobs\Models\JobApplication::STATUS_REVIEWING ? 'is-amber' : 'is-blue' }}">{{ ucfirst($application->status) }}</span></td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="3" class="empty">No applications waiting for review.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Postings by category</h2>
            <a class="btn btn-sm" href="{{ route('admin.jobs.categories.index') }}">Category breakdown</a>
        </div>
        <div class="panel-body">
            @include('admin.partials.bar-list', ['items' => $categoryItems])
        </div>
    </section>
@endsection
