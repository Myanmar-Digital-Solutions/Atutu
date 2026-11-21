@extends('admin.layouts.app')

@section('title', 'Job postings')
@section('heading', 'Jobs')
@section('subheading', 'Search, filter and moderate every job posting')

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
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.jobs.postings') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search title, company or employer">
                <select class="select" name="state" onchange="this.form.submit()">
                    <option value="all" @selected($state === 'all')>All states</option>
                    <option value="open" @selected($state === 'open')>Open</option>
                    <option value="closed" @selected($state === 'closed')>Closed</option>
                    <option value="expired" @selected($state === 'expired')>Expired</option>
                    <option value="featured" @selected($state === 'featured')>Featured</option>
                </select>
                <select class="select" name="category" onchange="this.form.submit()">
                    <option value="all" @selected($category === 'all')>All categories</option>
                    @foreach (\App\Modules\Jobs\Models\JobPosting::CATEGORIES as $option)
                        <option value="{{ $option }}" @selected($category === $option)>{{ str_replace('_', ' ', ucfirst($option)) }}</option>
                    @endforeach
                </select>
                <select class="select" name="type" onchange="this.form.submit()">
                    <option value="all" @selected($employmentType === 'all')>All employment types</option>
                    @foreach (\App\Modules\Jobs\Models\JobPosting::EMPLOYMENT_TYPES as $option)
                        <option value="{{ $option }}" @selected($employmentType === $option)>{{ str_replace('_', ' ', ucfirst($option)) }}</option>
                    @endforeach
                </select>
                <select class="select" name="sort" onchange="this.form.submit()">
                    <option value="newest" @selected($sort === 'newest')>Newest first</option>
                    <option value="oldest" @selected($sort === 'oldest')>Oldest first</option>
                    <option value="applications" @selected($sort === 'applications')>Most applications</option>
                    <option value="salary" @selected($sort === 'salary')>Highest salary</option>
                    <option value="ending" @selected($sort === 'ending')>Ending soon</option>
                </select>
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $state !== 'all' || $category !== 'all' || $employmentType !== 'all' || request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route('admin.jobs.postings') }}">Reset</a>
                @endif
            </form>
            <div class="profile-actions">
                <a class="btn btn-sm" href="{{ route('admin.jobs.export', request()->query()) }}">Export CSV</a>
                <span class="badge is-gray">{{ number_format($jobs->total()) }} postings</span>
            </div>
        </div>

        <form method="POST" action="{{ route('admin.jobs.bulk') }}" id="jobs-bulk">
            @csrf
            <div class="bulk-bar">
                <select class="select" name="action" required>
                    <option value="close">Close selected</option>
                    <option value="reopen">Reopen selected</option>
                    <option value="feature">Feature selected</option>
                    <option value="unfeature">Unfeature selected</option>
                    <option value="extend">Extend deadline</option>
                    <option value="delete">Delete selected</option>
                </select>
                <button class="btn btn-sm btn-primary" type="submit" onclick="return confirm('Apply this action to the selected job postings?');">Apply to selected</button>
                <span class="help">Reopening an expired posting resets its deadline; extending adds the standard posting window.</span>
            </div>
        </form>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th class="check-cell"><input type="checkbox" id="jobs-check-all" form="jobs-bulk" aria-label="Select all job postings"></th>
                        @include('admin.partials.sort-header', ['key' => 'newest', 'label' => 'Job', 'current' => $sort])
                        <th>Employer</th>
                        <th>Type</th>
                        @include('admin.partials.sort-header', ['key' => 'applications', 'label' => 'Applications', 'current' => $sort, 'numeric' => true])
                        <th>Status</th>
                        @include('admin.partials.sort-header', ['key' => 'ending', 'label' => 'Expires', 'current' => $sort])
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($jobs as $job)
                        <tr>
                            <td class="check-cell"><input type="checkbox" name="ids[]" form="jobs-bulk" value="{{ $job->id }}" aria-label="Select job {{ $job->id }}"></td>
                            <td>
                                <div class="cell-main">
                                    <a href="{{ route('admin.jobs.show', $job) }}">{{ $job->title }}</a>
                                    @if ($job->is_featured)
                                        <span class="badge is-violet tiny">Featured</span>
                                    @endif
                                </div>
                                <div class="cell-sub">{{ $job->company }}{{ $job->location ? ' · '.$job->location : '' }}{{ $job->is_remote ? ' · remote' : '' }}</div>
                            </td>
                            <td>
                                @if ($job->employer)
                                    <div class="cell-main"><a href="{{ route('admin.users.show', $job->user_id) }}">{{ $job->employer->displayName() }}</a></div>
                                @else
                                    <span class="badge is-gray">Platform</span>
                                @endif
                                @if ($job->business)
                                    <div class="cell-sub"><span class="badge is-blue tiny">Business</span> {{ $job->business->name }}</div>
                                @endif
                            </td>
                            <td class="cell-sub">
                                {{ str_replace('_', ' ', ucfirst($job->category)) }}
                                <div class="cell-sub">{{ str_replace('_', ' ', ucfirst($job->employment_type)) }}</div>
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
                            <td class="cell-sub">{{ $job->expires_at?->format('M j, Y') ?? 'No deadline' }}</td>
                            <td>
                                <div class="profile-actions">
                                    <a class="btn btn-sm" href="{{ route('admin.jobs.show', $job) }}">View</a>
                                    <a class="btn btn-sm" href="{{ route('admin.jobs.edit', $job) }}">Edit</a>
                                    <form method="POST" action="{{ route('admin.jobs.toggle', $job) }}">
                                        @csrf
                                        <button class="btn btn-sm" type="submit">{{ $job->is_active ? 'Close' : 'Reopen' }}</button>
                                    </form>
                                    <form method="POST" action="{{ route('admin.jobs.feature', $job) }}">
                                        @csrf
                                        <button class="btn btn-sm" type="submit">{{ $job->is_featured ? 'Unfeature' : 'Feature' }}</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="empty">No job postings match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $jobs])
        </div>
    </section>

    <script>
        (function () {
            var all = document.getElementById('jobs-check-all');
            if (!all) { return; }
            all.addEventListener('change', function () {
                document.querySelectorAll('input[name="ids[]"][form="jobs-bulk"]').forEach(function (box) {
                    box.checked = all.checked;
                });
            });
        })();
    </script>
@endsection
