@extends('admin.layouts.app')

@section('title', 'Job applications')
@section('heading', 'Jobs')
@section('subheading', 'Every application across the job board')

@section('content')
    @include('admin.jobs.partials.tabs')

    @php
        $statusTones = [
            \App\Modules\Jobs\Models\JobApplication::STATUS_SUBMITTED => 'is-blue',
            \App\Modules\Jobs\Models\JobApplication::STATUS_REVIEWING => 'is-amber',
            \App\Modules\Jobs\Models\JobApplication::STATUS_SHORTLISTED => 'is-violet',
        \App\Modules\Jobs\Models\JobApplication::STATUS_INTERVIEWED => 'is-violet',
        \App\Modules\Jobs\Models\JobApplication::STATUS_OFFER => 'is-green',
            \App\Modules\Jobs\Models\JobApplication::STATUS_HIRED => 'is-green',
            \App\Modules\Jobs\Models\JobApplication::STATUS_REJECTED => 'is-red',
            \App\Modules\Jobs\Models\JobApplication::STATUS_WITHDRAWN => 'is-gray',
        ];
    @endphp

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Applications</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">{{ $jobId > 0 ? 'For the selected posting' : 'All time' }}</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Submitted</span>
            <span class="stat-value">{{ number_format($stats['submitted']) }}</span>
            <span class="stat-hint">Awaiting review</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Reviewing</span>
            <span class="stat-value">{{ number_format($stats['reviewing']) }}</span>
            <span class="stat-hint">Being assessed</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Shortlisted</span>
            <span class="stat-value">{{ number_format($stats['shortlisted']) }}</span>
            <span class="stat-hint">Moved forward</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Hired</span>
            <span class="stat-value">{{ number_format($stats['hired']) }}</span>
            <span class="stat-hint">Accepted offers</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Rejected</span>
            <span class="stat-value">{{ number_format($stats['rejected']) }}</span>
            <span class="stat-hint">Not selected</span>
        </div>
        <div class="stat">
            <span class="stat-label">Withdrawn</span>
            <span class="stat-value">{{ number_format($stats['withdrawn'] ?? 0) }}</span>
            <span class="stat-hint">Pulled by applicants</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.jobs.applications.index') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search applicant, job or company">
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="all" @selected($status === 'all')>All statuses</option>
                    @foreach (\App\Modules\Jobs\Models\JobApplication::STATUSES as $option)
                        <option value="{{ $option }}" @selected($status === $option)>{{ ucfirst($option) }}</option>
                    @endforeach
                </select>
                <select class="select" name="job" onchange="this.form.submit()">
                    <option value="0" @selected($jobId === 0)>All postings</option>
                    @foreach ($jobOptions as $option)
                        <option value="{{ $option->id }}" @selected($jobId === $option->id)>{{ $option->title }} · {{ $option->company }}</option>
                    @endforeach
                </select>
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $status !== 'all' || $jobId > 0 || request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route('admin.jobs.applications.index') }}">Reset</a>
                @endif
            </form>
            <div class="profile-actions">
                <a class="btn btn-sm" href="{{ route('admin.jobs.applications.export', request()->query()) }}">Export CSV</a>
                <a class="btn btn-sm" href="{{ route('admin.jobs.postings') }}">All postings</a>
            </div>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Applicant</th>
                        <th>Job</th>
                        <th>Status</th>
                        <th>Cover letter</th>
                        <th>Applied</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($applications as $application)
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
                            <td>
                                <form method="POST" action="{{ route('admin.jobs.applications.status', [$application->job, $application]) }}">
                                    @csrf
                                    <select class="select" name="status" onchange="this.form.submit()" aria-label="Application status">
                                        @foreach (\App\Modules\Jobs\Models\JobApplication::STATUSES as $option)
                                            <option value="{{ $option }}" @selected($application->status === $option)>{{ ucfirst($option) }}</option>
                                        @endforeach
                                    </select>
                                    <noscript><button class="btn btn-sm" type="submit">Save</button></noscript>
                                </form>
                            </td>
                            <td class="cell-sub">{{ \Illuminate\Support\Str::limit($application->cover_letter ?: '—', 140) }}</td>
                            <td class="cell-sub">{{ $application->created_at?->format('M j, Y H:i') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="empty">No applications match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $applications])
        </div>
    </section>
@endsection
