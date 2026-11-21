@extends('admin.layouts.app')

@section('title', 'Courses')
@section('heading', 'Learning')
@section('subheading', 'Publish, feature and audit every course on the platform')

@section('content')
    @include('admin.learning.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Courses</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">All time</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Published</span>
            <span class="stat-value">{{ number_format($stats['published']) }}</span>
            <span class="stat-hint">Visible to learners</span>
        </div>
        <div class="stat is-gray">
            <span class="stat-label">Drafts</span>
            <span class="stat-value">{{ number_format($stats['draft']) }}</span>
            <span class="stat-hint">Not yet published</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Featured</span>
            <span class="stat-value">{{ number_format($stats['featured']) }}</span>
            <span class="stat-hint">Pinned in the app</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.learning.courses') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search title, slug or instructor">
                <select class="select" name="state" onchange="this.form.submit()">
                    <option value="all" @selected($state === 'all')>All states</option>
                    <option value="published" @selected($state === 'published')>Published</option>
                    <option value="draft" @selected($state === 'draft')>Drafts</option>
                    <option value="featured" @selected($state === 'featured')>Featured</option>
                    <option value="trashed" @selected($state === 'trashed')>Deleted</option>
                </select>
                <select class="select" name="category" onchange="this.form.submit()">
                    <option value="all" @selected($category === 'all')>All categories</option>
                    @foreach (\App\Modules\Learning\Models\Course::CATEGORIES as $option)
                        <option value="{{ $option }}" @selected($category === $option)>{{ ucfirst(str_replace('_', ' ', $option)) }}</option>
                    @endforeach
                </select>
                <select class="select" name="level" onchange="this.form.submit()">
                    <option value="all" @selected($level === 'all')>All levels</option>
                    @foreach (\App\Modules\Learning\Models\Course::LEVELS as $option)
                        <option value="{{ $option }}" @selected($level === $option)>{{ ucfirst(str_replace('_', ' ', $option)) }}</option>
                    @endforeach
                </select>
                <select class="select" name="sort" onchange="this.form.submit()">
                    <option value="newest" @selected($sort === 'newest')>Newest first</option>
                    <option value="oldest" @selected($sort === 'oldest')>Oldest first</option>
                    <option value="popular" @selected($sort === 'popular')>Most students</option>
                    <option value="rating" @selected($sort === 'rating')>Best rated</option>
                    <option value="revenue" @selected($sort === 'revenue')>Highest revenue</option>
                    <option value="price" @selected($sort === 'price')>Highest price</option>
                </select>
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $state !== 'all' || $category !== 'all' || $level !== 'all' || request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route('admin.learning.courses') }}">Reset</a>
                @endif
            </form>
            <div class="profile-actions">
                <span class="badge is-gray">{{ number_format($courses->total()) }} courses</span>
                <a class="btn btn-sm" href="{{ route('admin.learning.courses.export', request()->query()) }}">Export CSV</a>
            </div>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Course</th>
                        <th>Instructor</th>
                        <th>Category</th>
                        <th class="num">Price</th>
                        <th class="num">Students</th>
                        <th class="num">Revenue</th>
                        <th>State</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($courses as $course)
                        <tr>
                            <td>
                                <div class="cell-main">
                                    @if ($course->trashed())
                                        {{ $course->title }}
                                    @else
                                        <a href="{{ route('admin.learning.courses.show', $course) }}">{{ $course->title }}</a>
                                    @endif
                                    @if ($course->is_featured)
                                        <span class="badge is-violet tiny">Featured</span>
                                    @endif
                                </div>
                                <div class="cell-sub mono">{{ $course->slug }}</div>
                            </td>
                            <td>
                                @if ($course->instructor)
                                    <div class="cell-main"><a href="{{ route('admin.users.show', $course->user_id) }}">{{ $course->instructor->displayName() }}</a></div>
                                @else
                                    <span class="badge is-gray">No instructor</span>
                                @endif
                            </td>
                            <td class="cell-sub">
                                {{ ucfirst(str_replace('_', ' ', $course->category)) }}
                                <div class="cell-sub">{{ ucfirst(str_replace('_', ' ', $course->level)) }}</div>
                            </td>
                            <td class="num">{{ $course->isFree() ? 'Free' : \App\Modules\Wallet\Support\Money::format($course->price, $course->currency) }}</td>
                            <td class="num">{{ number_format($course->students_count) }}</td>
                            <td class="num">{{ number_format((int) $course->revenue) }}</td>
                            <td>
                                @if ($course->trashed())
                                    <span class="badge is-red">Deleted</span>
                                @elseif ($course->is_published)
                                    <span class="badge is-green">Published</span>
                                @else
                                    <span class="badge is-gray">Draft</span>
                                @endif
                            </td>
                            <td>
                                <div class="profile-actions">
                                    @if ($course->trashed())
                                        <form method="POST" action="{{ route('admin.learning.courses.restore', $course->id) }}">
                                            @csrf
                                            <button class="btn btn-sm" type="submit">Restore</button>
                                        </form>
                                    @else
                                        <a class="btn btn-sm" href="{{ route('admin.learning.courses.show', $course) }}">View</a>
                                        <form method="POST" action="{{ route('admin.learning.courses.publish', $course) }}">
                                            @csrf
                                            <button class="btn btn-sm" type="submit">{{ $course->is_published ? 'Unpublish' : 'Publish' }}</button>
                                        </form>
                                        <form method="POST" action="{{ route('admin.learning.courses.feature', $course) }}">
                                            @csrf
                                            <button class="btn btn-sm" type="submit">{{ $course->is_featured ? 'Unfeature' : 'Feature' }}</button>
                                        </form>
                                        <form method="POST" action="{{ route('admin.learning.courses.destroy', $course) }}" onsubmit="return confirm('Delete this course? Enrollments and reviews are kept.');">
                                            @csrf
                                            @method('DELETE')
                                            <button class="btn btn-sm btn-danger" type="submit">Delete</button>
                                        </form>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="empty">No courses match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $courses])
        </div>
    </section>
@endsection
