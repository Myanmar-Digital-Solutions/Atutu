@extends('admin.layouts.app')

@section('title', 'Learning')
@section('heading', 'Learning')
@section('subheading', 'Courses, instructors, enrollments and revenue')

@section('content')
    @include('admin.learning.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Courses</span>
            <span class="stat-value">{{ number_format($stats['courses']) }}</span>
            <span class="stat-hint">{{ number_format($stats['published']) }} published</span>
        </div>
        <div class="stat is-gray">
            <span class="stat-label">Drafts</span>
            <span class="stat-value">{{ number_format($stats['draft']) }}</span>
            <span class="stat-hint">Hidden from learners</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Featured</span>
            <span class="stat-value">{{ number_format($stats['featured']) }}</span>
            <span class="stat-hint">Pinned in the app</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Instructors</span>
            <span class="stat-value">{{ number_format($stats['instructors']) }}</span>
            <span class="stat-hint">Profiles on record</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Enrollments</span>
            <span class="stat-value">{{ number_format($stats['enrollments']) }}</span>
            <span class="stat-hint">{{ number_format($stats['completed']) }} completed</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Revenue</span>
            <span class="stat-value">{{ number_format($stats['revenue']) }}</span>
            <span class="stat-hint">{{ number_format($stats['reviews']) }} reviews · {{ number_format($stats['rating'], 2) }} average</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Enrollments per day</h2>
            <div class="profile-actions">
                <a class="btn btn-sm" href="{{ route('admin.learning.courses') }}">All courses</a>
                <a class="btn btn-sm" href="{{ route('admin.learning.enrollments') }}">All enrollments</a>
                <a class="btn btn-sm" href="{{ route('admin.learning.courses.export', request()->query()) }}">Export courses</a>
            </div>
        </div>
        <div class="panel-body">
            @include('admin.partials.chart', ['series' => $series, 'label' => 'Course enrollments'])
        </div>
    </section>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Recent courses</h2>
                <a class="btn btn-sm" href="{{ route('admin.learning.courses', ['sort' => 'newest']) }}">View all</a>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Course</th>
                            <th class="num">Students</th>
                            <th>State</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($recentCourses as $course)
                            <tr>
                                <td>
                                    <div class="cell-main">
                                        <a href="{{ route('admin.learning.courses.show', $course) }}">{{ $course->title }}</a>
                                        @if ($course->is_featured)
                                            <span class="badge is-violet tiny">Featured</span>
                                        @endif
                                    </div>
                                    <div class="cell-sub">{{ $course->instructor?->displayName() ?? 'No instructor' }} · {{ ucfirst(str_replace('_', ' ', $course->category)) }}</div>
                                </td>
                                <td class="num">{{ number_format($course->students_count) }}</td>
                                <td>
                                    @if ($course->trashed())
                                        <span class="badge is-red">Deleted</span>
                                    @elseif ($course->is_published)
                                        <span class="badge is-green">Published</span>
                                    @else
                                        <span class="badge is-gray">Draft</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="3" class="empty">No courses yet.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Top courses</h2>
                <span class="badge is-gray">By students</span>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Course</th>
                            <th class="num">Students</th>
                            <th class="num">Rating</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($topCourses as $course)
                            <tr>
                                <td>
                                    <div class="cell-main"><a href="{{ route('admin.learning.courses.show', $course) }}">{{ $course->title }}</a></div>
                                    <div class="cell-sub">{{ $course->instructor?->displayName() ?? 'No instructor' }}</div>
                                </td>
                                <td class="num">{{ number_format($course->students_count) }}</td>
                                <td class="num">{{ number_format($course->rating_avg, 1) }} ({{ number_format($course->reviews_count) }})</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="3" class="empty">No courses yet.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Recent enrollments</h2>
            <a class="btn btn-sm" href="{{ route('admin.learning.enrollments') }}">View all</a>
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
                    </tr>
                </thead>
                <tbody>
                    @forelse ($recentEnrollments as $enrollment)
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
                            <td class="cell-sub">{{ ($enrollment->enrolled_at ?? $enrollment->created_at)?->format('M j, Y') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No enrollments yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
