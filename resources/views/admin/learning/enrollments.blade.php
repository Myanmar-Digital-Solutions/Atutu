@extends('admin.layouts.app')

@section('title', 'Enrollments')
@section('heading', 'Learning')
@section('subheading', 'Every learner, payment and completion across Learning')

@section('content')
    @include('admin.learning.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Enrollments</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">All time</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Active</span>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <span class="stat-hint">In progress</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Completed</span>
            <span class="stat-value">{{ number_format($stats['completed']) }}</span>
            <span class="stat-hint">Finished the course</span>
        </div>
        <div class="stat is-gray">
            <span class="stat-label">Free</span>
            <span class="stat-value">{{ number_format($stats['free']) }}</span>
            <span class="stat-hint">{{ number_format($stats['paid']) }} paid</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Revenue</span>
            <span class="stat-value">{{ number_format($stats['revenue']) }}</span>
            <span class="stat-hint">Collected from enrollments</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.learning.enrollments') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search student or course">
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="all" @selected($status === 'all')>All enrollments</option>
                    <option value="active" @selected($status === 'active')>In progress</option>
                    <option value="completed" @selected($status === 'completed')>Completed</option>
                    <option value="paid" @selected($status === 'paid')>Paid</option>
                    <option value="free" @selected($status === 'free')>Free</option>
                </select>
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $status !== 'all' || request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route('admin.learning.enrollments') }}">Reset</a>
                @endif
            </form>
            <div class="profile-actions">
                <span class="badge is-gray">{{ number_format($enrollments->total()) }} enrollments</span>
                <a class="btn btn-sm" href="{{ route('admin.learning.enrollments.export', request()->query()) }}">Export CSV</a>
            </div>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Student</th>
                        <th>Course</th>
                        <th class="num">Paid</th>
                        <th class="num">Progress</th>
                        <th>Status</th>
                        <th>Enrolled</th>
                        <th>Completed</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($enrollments as $enrollment)
                        <tr>
                            <td>
                                @if ($enrollment->user)
                                    <div class="cell-main"><a href="{{ route('admin.users.show', $enrollment->user_id) }}">{{ $enrollment->user->displayName() }}</a></div>
                                    <div class="cell-sub">{{ $enrollment->user->phone }}</div>
                                @else
                                    <span class="badge is-gray">Deleted member</span>
                                @endif
                            </td>
                            <td>
                                @if ($enrollment->course)
                                    <div class="cell-main"><a href="{{ route('admin.learning.courses.show', $enrollment->course_id) }}">{{ $enrollment->course->title }}</a></div>
                                    <div class="cell-sub">{{ $enrollment->course->instructor?->displayName() }}</div>
                                @else
                                    <span class="badge is-gray">Deleted course</span>
                                @endif
                            </td>
                            <td class="num">{{ $enrollment->price_paid > 0 ? \App\Modules\Wallet\Support\Money::format($enrollment->price_paid, $enrollment->currency) : 'Free' }}</td>
                            <td class="num">{{ number_format($enrollment->progress_percent) }}%</td>
                            <td>
                                @if ($enrollment->completed_at !== null)
                                    <span class="badge is-green">Completed</span>
                                @else
                                    <span class="badge is-blue">Active</span>
                                @endif
                            </td>
                            <td class="cell-sub">{{ ($enrollment->enrolled_at ?? $enrollment->created_at)?->format('M j, Y H:i') }}</td>
                            <td class="cell-sub">{{ $enrollment->completed_at?->format('M j, Y H:i') ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No enrollments match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $enrollments])
        </div>
    </section>
@endsection
