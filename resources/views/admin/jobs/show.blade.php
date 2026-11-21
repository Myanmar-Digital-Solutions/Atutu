@extends('admin.layouts.app')

@section('title', 'Job #'.$job->id)
@section('heading', 'Jobs')
@section('subheading', $job->title.' · '.$job->company.' · posted '.$job->created_at?->format('M j, Y H:i'))

@section('content')
    @include('admin.jobs.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Applications</span>
            <span class="stat-value">{{ number_format($job->applications_count) }}</span>
            <span class="stat-hint">{{ number_format((int) ($statusCounts[\App\Modules\Jobs\Models\JobApplication::STATUS_HIRED] ?? 0)) }} hired · {{ number_format((int) ($statusCounts[\App\Modules\Jobs\Models\JobApplication::STATUS_WITHDRAWN] ?? 0)) }} withdrawn</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Status</span>
            <span class="stat-value">{{ ! $job->is_active ? 'Closed' : ($job->expires_at !== null && $job->expires_at->isPast() ? 'Expired' : 'Open') }}</span>
            <span class="stat-hint">{{ $job->is_featured ? 'Featured posting' : 'Standard posting' }}</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Posting fee</span>
            <span class="stat-value">{{ number_format($job->fee_paid) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($job->currency) }} paid</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Expires</span>
            <span class="stat-value">{{ $job->expires_at?->format('M j') ?? '—' }}</span>
            <span class="stat-hint">{{ $job->is_remote ? 'Remote role' : 'On-site role' }}</span>
        </div>
    </div>

    <section class="panel">
        <div class="profile">
            <div class="profile-id">
                <div>
                    <div class="profile-name">
                        {{ $job->title }}
                        @if (! $job->is_active)
                            <span class="badge is-gray">Closed</span>
                        @elseif ($job->expires_at !== null && $job->expires_at->isPast())
                            <span class="badge is-red">Expired</span>
                        @else
                            <span class="badge is-green">Open</span>
                        @endif
                        @if ($job->is_featured)
                            <span class="badge is-violet">Featured</span>
                        @endif
                    </div>
                    <div class="profile-sub">{{ $job->company }}{{ $job->location ? ' · '.$job->location : '' }}{{ $job->is_remote ? ' · remote' : '' }}</div>
                </div>
            </div>
            <div class="profile-actions">
                <a class="btn" href="{{ route('admin.jobs.postings') }}">Back to postings</a>
                <a class="btn" href="{{ route('admin.jobs.edit', $job) }}">Edit posting</a>
                <form method="POST" action="{{ route('admin.jobs.toggle', $job) }}">
                    @csrf
                    <button class="btn" type="submit">{{ $job->is_active ? 'Close posting' : 'Reopen posting' }}</button>
                </form>
                <form method="POST" action="{{ route('admin.jobs.feature', $job) }}">
                    @csrf
                    <button class="btn" type="submit">{{ $job->is_featured ? 'Unfeature' : 'Feature' }}</button>
                </form>
                <form method="POST" action="{{ route('admin.jobs.destroy', $job) }}" onsubmit="return confirm('Delete this job posting and all its applications?');">
                    @csrf
                    @method('DELETE')
                    <button class="btn btn-danger" type="submit">Delete</button>
                </form>
            </div>
        </div>

        <div class="detail-grid">
            <div>
                <div class="detail-label">Employer</div>
                <div class="detail-value">
                    @if ($job->employer)
                        <a href="{{ route('admin.users.show', $job->user_id) }}">{{ $job->employer->displayName() }}</a>
                    @else
                        Platform
                    @endif
                    @if ($job->business)
                        <div class="cell-sub"><span class="badge is-blue tiny">Business</span> {{ $job->business->name }}</div>
                    @endif
                </div>
            </div>
            <div>
                <div class="detail-label">Category</div>
                <div class="detail-value">{{ str_replace('_', ' ', ucfirst($job->category)) }}</div>
            </div>
            <div>
                <div class="detail-label">Employment type</div>
                <div class="detail-value">{{ str_replace('_', ' ', ucfirst($job->employment_type)) }}</div>
            </div>
            <div>
                <div class="detail-label">Salary</div>
                <div class="detail-value">
                    @if ($job->salary_min || $job->salary_max)
                        {{ number_format($job->salary_min ?? 0) }} – {{ \App\Modules\Wallet\Support\Money::format($job->salary_max ?? 0, $job->currency) }}
                    @else
                        Not disclosed
                    @endif
                </div>
            </div>
            <div>
                <div class="detail-label">Applications</div>
                <div class="detail-value">{{ number_format($job->applications_count) }}</div>
            </div>
            <div>
                <div class="detail-label">Posting fee</div>
                <div class="detail-value">{{ \App\Modules\Wallet\Support\Money::format($job->fee_paid, $job->currency) }}</div>
            </div>
            <div>
                <div class="detail-label">Expires</div>
                <div class="detail-value">{{ $job->expires_at?->format('M j, Y H:i') ?? 'No deadline' }}</div>
            </div>
            <div>
                <div class="detail-label">Featured until</div>
                <div class="detail-value">{{ $job->featured_until?->format('M j, Y H:i') ?? ($job->is_featured ? 'Indefinite' : '—') }}</div>
            </div>
            <div>
                <div class="detail-label">Renewed</div>
                <div class="detail-value">{{ $job->renewed_at?->format('M j, Y H:i') ?? 'Never' }}</div>
            </div>
            <div>
                <div class="detail-label">Views</div>
                <div class="detail-value">{{ number_format((int) $job->views_count) }}</div>
            </div>
            <div>
                <div class="detail-label">Contact</div>
                <div class="detail-value">{{ $job->contact_email ?: '—' }}{{ $job->contact_phone ? ' · '.$job->contact_phone : '' }}</div>
            </div>
            <div>
                <div class="detail-label">Apply link</div>
                <div class="detail-value">
                    @if ($job->apply_url)
                        <a href="{{ $job->apply_url }}" target="_blank" rel="noopener noreferrer">{{ $job->apply_url }}</a>
                    @else
                        In-app
                    @endif
                </div>
            </div>
            <div>
                <div class="detail-label">Slug</div>
                <div class="detail-value mono">{{ $job->slug }}</div>
            </div>
        </div>
    </section>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Description</h2>
            </div>
            <div class="panel-body">
                <p style="white-space: pre-wrap; margin: 0;">{{ $job->description ?: 'No description.' }}</p>
                @if (! empty($job->skills))
                    <div style="margin-top:12px; display:flex; flex-wrap:wrap; gap:6px;">
                        @foreach ($job->skills as $skill)
                            <span class="badge is-gray">{{ $skill }}</span>
                        @endforeach
                    </div>
                @endif
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Requirements</h2>
            </div>
            <div class="panel-body">
                <p style="white-space: pre-wrap; margin: 0;">{{ $job->requirements ?: 'No requirements listed.' }}</p>
            </div>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Applications</h2>
            <div class="profile-actions">
                <form class="filters" method="GET" action="{{ route('admin.jobs.show', $job) }}">
                    <select class="select" name="status" onchange="this.form.submit()">
                        <option value="all" @selected($status === 'all')>All statuses</option>
                        @foreach (\App\Modules\Jobs\Models\JobApplication::STATUSES as $option)
                            <option value="{{ $option }}" @selected($status === $option)>{{ ucfirst($option) }}</option>
                        @endforeach
                    </select>
                </form>
                <a class="btn btn-sm" href="{{ route('admin.jobs.applications.export', array_filter(['job' => $job->id, 'status' => $status !== 'all' ? $status : null])) }}">Export CSV</a>
                <a class="btn btn-sm" href="{{ route('admin.jobs.applications.index', ['job' => $job->id]) }}">All applications</a>
            </div>
        </div>
        <div class="panel-body" style="display:flex;gap:8px;flex-wrap:wrap;">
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
            <span class="badge is-gray">All {{ number_format($job->applications_count) }}</span>
            @foreach (\App\Modules\Jobs\Models\JobApplication::STATUSES as $option)
                <span class="badge {{ $statusTones[$option] ?? 'is-gray' }}">{{ ucfirst($option) }} {{ number_format((int) ($statusCounts[$option] ?? 0)) }}</span>
            @endforeach
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Applicant</th>
                        <th>Status</th>
                        <th>Interview</th>
                        <th>Cover letter</th>
                        <th>Submitted</th>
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
                                <form method="POST" action="{{ route('admin.jobs.applications.status', [$job, $application]) }}">
                                    @csrf
                                    <select class="select" name="status" onchange="this.form.submit()" aria-label="Application status">
                                        @foreach (\App\Modules\Jobs\Models\JobApplication::STATUSES as $option)
                                            <option value="{{ $option }}" @selected($application->status === $option)>{{ ucfirst($option) }}</option>
                                        @endforeach
                                    </select>
                                    <noscript><button class="btn btn-sm" type="submit">Save</button></noscript>
                                </form>
                            </td>
                            <td class="cell-sub">
                                @if ($application->interview_at)
                                    {{ $application->interview_at->format('M j, Y H:i') }}
                                    <div class="cell-sub">{{ ucfirst($application->interview_mode ?: 'onsite') }}{{ $application->interview_location ? ' · '.$application->interview_location : '' }}</div>
                                @else
                                    —
                                @endif
                            </td>
                            <td class="cell-sub">{{ \Illuminate\Support\Str::limit($application->cover_letter ?: '—', 120) }}</td>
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
