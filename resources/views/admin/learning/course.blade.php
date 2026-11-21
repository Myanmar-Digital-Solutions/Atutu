@extends('admin.layouts.app')

@section('title', 'Course #'.$course->id)
@section('heading', 'Learning')
@section('subheading', $course->title.' · '.($course->instructor?->displayName() ?? 'No instructor').' · '.ucfirst(str_replace('_', ' ', $course->category)))

@section('content')
    @include('admin.learning.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <div class="stat-label">Students</div>
            <div class="stat-value">{{ number_format($course->students_count) }}</div>
            <div class="stat-hint">{{ number_format($completed) }} completed</div>
        </div>
        <div class="stat is-violet">
            <div class="stat-label">Lessons</div>
            <div class="stat-value">{{ number_format($course->lessons_count) }}</div>
            <div class="stat-hint">{{ number_format($course->sections->count()) }} sections</div>
        </div>
        <div class="stat is-amber">
            <div class="stat-label">Rating</div>
            <div class="stat-value">{{ number_format($course->rating_avg, 2) }}</div>
            <div class="stat-hint">{{ number_format($course->reviews_count) }} reviews</div>
        </div>
        <div class="stat is-green">
            <div class="stat-label">Revenue</div>
            <div class="stat-value">{{ number_format($revenue) }}</div>
            <div class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($course->currency) }}</div>
        </div>
        <div class="stat is-gray">
            <div class="stat-label">Avg progress</div>
            <div class="stat-value">{{ number_format($averageProgress) }}%</div>
            <div class="stat-hint">{{ number_format($course->enrollments->count()) }} enrollments</div>
        </div>
    </div>

    <section class="panel">
        <div class="profile">
            <div class="profile-id">
                @if ($course->thumbnail_url)
                    <img class="thumb" src="{{ $course->thumbnail_url }}" alt="">
                @endif
                <div>
                    <div class="profile-name">
                        {{ $course->title }}
                        @if ($course->is_published)
                            <span class="badge is-green">Published</span>
                        @else
                            <span class="badge is-gray">Draft</span>
                        @endif
                        @if ($course->is_featured)
                            <span class="badge is-violet">Featured</span>
                        @endif
                        @if ($course->isFree())
                            <span class="badge is-blue">Free</span>
                        @endif
                    </div>
                    <div class="profile-sub">{{ $course->subtitle ?: 'No subtitle' }}</div>
                </div>
            </div>
            <div class="profile-actions">
                <a class="btn" href="{{ route('admin.learning.courses') }}">Back to courses</a>
                <form method="POST" action="{{ route('admin.learning.courses.publish', $course) }}">
                    @csrf
                    <button class="btn" type="submit">{{ $course->is_published ? 'Unpublish' : 'Publish' }}</button>
                </form>
                <form method="POST" action="{{ route('admin.learning.courses.feature', $course) }}">
                    @csrf
                    <button class="btn" type="submit">{{ $course->is_featured ? 'Unfeature' : 'Feature' }}</button>
                </form>
                <form method="POST" action="{{ route('admin.learning.courses.destroy', $course) }}" onsubmit="return confirm('Delete this course? Enrollments and reviews are kept.');">
                    @csrf
                    @method('DELETE')
                    <button class="btn btn-danger" type="submit">Delete</button>
                </form>
            </div>
        </div>

        <div class="detail-grid">
            <div>
                <div class="detail-label">Instructor</div>
                <div class="detail-value">
                    @if ($course->instructor)
                        <a href="{{ route('admin.users.show', $course->user_id) }}">{{ $course->instructor->displayName() }}</a>
                    @else
                        —
                    @endif
                </div>
            </div>
            <div>
                <div class="detail-label">Category</div>
                <div class="detail-value">{{ ucfirst(str_replace('_', ' ', $course->category)) }}</div>
            </div>
            <div>
                <div class="detail-label">Level</div>
                <div class="detail-value">{{ ucfirst(str_replace('_', ' ', $course->level)) }}</div>
            </div>
            <div>
                <div class="detail-label">Language</div>
                <div class="detail-value">{{ $course->language ?: '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Price</div>
                <div class="detail-value">{{ $course->isFree() ? 'Free' : \App\Modules\Wallet\Support\Money::format($course->price, $course->currency) }}</div>
            </div>
            <div>
                <div class="detail-label">Students</div>
                <div class="detail-value">{{ number_format($course->students_count) }}</div>
            </div>
            <div>
                <div class="detail-label">Enrollments</div>
                <div class="detail-value">{{ number_format($course->enrollments->count()) }} · {{ number_format($completed) }} completed</div>
            </div>
            <div>
                <div class="detail-label">Average progress</div>
                <div class="detail-value">{{ number_format($averageProgress) }}%</div>
            </div>
            <div>
                <div class="detail-label">Revenue</div>
                <div class="detail-value">{{ \App\Modules\Wallet\Support\Money::format($revenue, $course->currency) }}</div>
            </div>
            <div>
                <div class="detail-label">Rating</div>
                <div class="detail-value">{{ number_format($course->rating_avg, 2) }} ({{ number_format($course->reviews_count) }} reviews)</div>
            </div>
            <div>
                <div class="detail-label">Lessons</div>
                <div class="detail-value">{{ number_format($course->lessons_count) }}</div>
            </div>
            <div>
                <div class="detail-label">Published</div>
                <div class="detail-value">{{ $course->published_at?->format('M j, Y H:i') ?? 'Not published' }}</div>
            </div>
            <div>
                <div class="detail-label">Slug</div>
                <div class="detail-value mono">{{ $course->slug }}</div>
            </div>
            <div>
                <div class="detail-label">Created</div>
                <div class="detail-value">{{ $course->created_at?->format('M j, Y H:i') }}</div>
            </div>
        </div>
    </section>

    @if ($course->outcomes || $course->requirements || $course->audience)
        <div class="grid-2">
            @foreach (['outcomes' => 'What learners gain', 'requirements' => 'Requirements', 'audience' => 'Who this is for'] as $field => $label)
                @if (! empty($course->{$field}))
                    <section class="panel">
                        <div class="panel-head">
                            <h2 class="panel-title">{{ $label }}</h2>
                        </div>
                        <div class="panel-body">
                            <ul style="margin: 0; padding-left: 18px;">
                                @foreach ($course->{$field} as $item)
                                    <li>{{ $item }}</li>
                                @endforeach
                            </ul>
                        </div>
                    </section>
                @endif
            @endforeach
        </div>
    @endif

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Description</h2>
        </div>
        <div class="panel-body">
            <p style="white-space: pre-wrap; margin: 0;">{{ $course->description ?: 'No description.' }}</p>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Curriculum</h2>
            <span class="badge is-gray">{{ number_format($course->sections->count()) }} sections</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Lesson</th>
                        <th>Section</th>
                        <th class="num">Duration</th>
                        <th>Preview</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($course->sections as $section)
                        @forelse ($section->lessons as $lesson)
                            <tr>
                                <td>
                                    <div class="cell-main">{{ $lesson->title }}</div>
                                    <div class="cell-sub mono">{{ $lesson->video_url ?: 'No video' }}</div>
                                </td>
                                <td class="cell-sub">{{ $section->title }}</td>
                                <td class="num">
                                    @if ((int) $lesson->duration_seconds > 0)
                                        {{ sprintf('%dm %02ds', intdiv((int) $lesson->duration_seconds, 60), (int) $lesson->duration_seconds % 60) }}
                                    @else
                                        —
                                    @endif
                                </td>
                                <td>
                                    @if ($lesson->is_preview)
                                        <span class="badge is-blue">Preview</span>
                                    @else
                                        <span class="badge is-gray">Enrolled</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4" class="empty">No lessons in “{{ $section->title }}”.</td>
                            </tr>
                        @endforelse
                    @empty
                        <tr>
                            <td colspan="4" class="empty">No curriculum yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Enrollments</h2>
            <a class="btn btn-sm" href="{{ route('admin.learning.enrollments', ['q' => $course->title]) }}">Open enrollment log</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Student</th>
                        <th class="num">Paid</th>
                        <th class="num">Progress</th>
                        <th>Status</th>
                        <th>Enrolled</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($course->enrollments->sortByDesc('id')->take(15) as $enrollment)
                        <tr>
                            <td>
                                @if ($enrollment->user)
                                    <div class="cell-main"><a href="{{ route('admin.users.show', $enrollment->user_id) }}">{{ $enrollment->user->displayName() }}</a></div>
                                    <div class="cell-sub">{{ $enrollment->user->phone }}</div>
                                @else
                                    <span class="badge is-gray">Deleted member</span>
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
                            <td colspan="5" class="empty">No enrollments yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Reviews</h2>
            <span class="badge is-gray">{{ number_format($course->reviews->count()) }}</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Learner</th>
                        <th class="num">Rating</th>
                        <th>Comment</th>
                        <th>Posted</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($course->reviews->sortByDesc('id') as $review)
                        <tr>
                            <td>
                                @if ($review->user)
                                    <div class="cell-main"><a href="{{ route('admin.users.show', $review->user_id) }}">{{ $review->user->displayName() }}</a></div>
                                @else
                                    <span class="badge is-gray">Deleted member</span>
                                @endif
                            </td>
                            <td class="num">{{ number_format($review->rating) }} / 5</td>
                            <td class="cell-sub">{{ \Illuminate\Support\Str::limit($review->comment, 160) ?: '—' }}</td>
                            <td class="cell-sub">{{ $review->created_at?->format('M j, Y') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="empty">No reviews yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
