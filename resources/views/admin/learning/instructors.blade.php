@extends('admin.layouts.app')

@section('title', 'Instructors')
@section('heading', 'Learning')
@section('subheading', 'Everyone teaching a course on Atutu Learning')

@section('content')
    @include('admin.learning.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Instructors</span>
            <span class="stat-value">{{ number_format($stats['instructors']) }}</span>
            <span class="stat-hint">Profiles on record</span>
        </div>
        <div class="stat">
            <span class="stat-label">With courses</span>
            <span class="stat-value">{{ number_format($stats['with_courses']) }}</span>
            <span class="stat-hint">Have at least one course</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Published courses</span>
            <span class="stat-value">{{ number_format($stats['published']) }}</span>
            <span class="stat-hint">Visible to learners</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Students</span>
            <span class="stat-value">{{ number_format($stats['students']) }}</span>
            <span class="stat-hint">Unique learners</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.learning.instructors') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search name, username, phone or email">
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '')
                    <a class="btn btn-muted" href="{{ route('admin.learning.instructors') }}">Reset</a>
                @endif
            </form>
            <span class="badge is-gray">{{ number_format($instructors->total()) }} instructors</span>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Instructor</th>
                        <th>Headline</th>
                        <th class="num">Courses</th>
                        <th class="num">Students</th>
                        <th class="num">Revenue</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($instructors as $instructor)
                        <tr>
                            <td>
                                <div class="cell-main"><a href="{{ route('admin.learning.instructors.show', $instructor) }}">{{ $instructor->displayName() }}</a></div>
                                <div class="cell-sub">{{ $instructor->phone }}{{ $instructor->email ? ' · '.$instructor->email : '' }}</div>
                            </td>
                            <td class="cell-sub">{{ $instructor->instructorProfile?->headline ?: '—' }}</td>
                            <td class="num">{{ number_format($instructor->taught_courses_count) }}</td>
                            <td class="num">{{ number_format($instructor->course_enrollments_count) }}</td>
                            <td class="num">{{ number_format((int) $instructor->revenue) }}</td>
                            <td>
                                <div class="profile-actions">
                                    <a class="btn btn-sm" href="{{ route('admin.learning.instructors.show', $instructor) }}">View</a>
                                    <a class="btn btn-sm" href="{{ route('admin.learning.courses', ['q' => $instructor->name ?: $instructor->username]) }}">Courses</a>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No instructors match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $instructors])
        </div>
    </section>
@endsection
