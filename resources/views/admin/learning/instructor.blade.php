@extends('admin.layouts.app')

@section('title', 'Instructor · '.$user->displayName())
@section('heading', 'Learning')
@section('subheading', $user->displayName().' · '.($user->instructorProfile?->headline ?: 'Learning instructor'))

@section('content')
    @include('admin.learning.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <div class="stat-label">Courses</div>
            <div class="stat-value">{{ number_format($courses->count()) }}</div>
            <div class="stat-hint">{{ number_format($courses->where('is_published', true)->count()) }} published</div>
        </div>
        <div class="stat is-violet">
            <div class="stat-label">Students</div>
            <div class="stat-value">{{ number_format($students) }}</div>
            <div class="stat-hint">{{ number_format($enrollments->count()) }} recent enrollments</div>
        </div>
        <div class="stat is-green">
            <div class="stat-label">Revenue</div>
            <div class="stat-value">{{ number_format($revenue) }}</div>
            <div class="stat-hint">Lifetime course sales</div>
        </div>
        <div class="stat is-amber">
            <div class="stat-label">Rating</div>
            <div class="stat-value">{{ number_format($courses->avg('rating_avg') ?? 0, 2) }}</div>
            <div class="stat-hint">{{ number_format($courses->sum('reviews_count')) }} reviews</div>
        </div>
    </div>

    <section class="panel">
        <div class="profile">
            <div class="profile-id">
                <span class="avatar">{{ mb_strtoupper(mb_substr($user->displayName(), 0, 1)) }}</span>
                <div>
                    <div class="profile-name">
                        {{ $user->displayName() }}
                        @if ($user->instructorProfile)
                            <span class="badge is-blue">Instructor profile</span>
                        @else
                            <span class="badge is-gray">No profile</span>
                        @endif
                        @if ($user->isBanned())
                            <span class="badge is-red">Banned</span>
                        @endif
                    </div>
                    <div class="profile-sub">{{ $user->phone }}{{ $user->email ? ' · '.$user->email : '' }}</div>
                </div>
            </div>
            <div class="profile-actions">
                <a class="btn" href="{{ route('admin.learning.instructors') }}">Back to instructors</a>
                <a class="btn" href="{{ route('admin.users.show', $user) }}">Member record</a>
            </div>
        </div>

        <div class="detail-grid">
            <div>
                <div class="detail-label">Courses</div>
                <div class="detail-value">{{ number_format($courses->count()) }} · {{ number_format($courses->where('is_published', true)->count()) }} published</div>
            </div>
            <div>
                <div class="detail-label">Students</div>
                <div class="detail-value">{{ number_format($students) }}</div>
            </div>
            <div>
                <div class="detail-label">Revenue</div>
                <div class="detail-value">{{ number_format($revenue) }}</div>
            </div>
            <div>
                <div class="detail-label">Website</div>
                <div class="detail-value">
                    @if ($user->instructorProfile?->website)
                        <a href="{{ $user->instructorProfile->website }}" target="_blank" rel="noopener noreferrer">{{ $user->instructorProfile->website }}</a>
                    @else
                        —
                    @endif
                </div>
            </div>
            <div>
                <div class="detail-label">Member since</div>
                <div class="detail-value">{{ $user->created_at?->format('M j, Y') }}</div>
            </div>
        </div>
    </section>

    @if ($user->instructorProfile?->bio)
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Bio</h2>
            </div>
            <div class="panel-body">
                <p style="white-space: pre-wrap; margin: 0;">{{ $user->instructorProfile->bio }}</p>
            </div>
        </section>
    @endif

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Courses</h2>
            <span class="badge is-gray">{{ number_format($courses->count()) }}</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Course</th>
                        <th>Category</th>
                        <th class="num">Price</th>
                        <th class="num">Students</th>
                        <th class="num">Reviews</th>
                        <th>State</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($courses as $course)
                        <tr>
                            <td>
                                <div class="cell-main"><a href="{{ route('admin.learning.courses.show', $course) }}">{{ $course->title }}</a></div>
                                <div class="cell-sub mono">{{ $course->slug }}</div>
                            </td>
                            <td class="cell-sub">{{ ucfirst(str_replace('_', ' ', $course->category)) }}</td>
                            <td class="num">{{ $course->isFree() ? 'Free' : \App\Modules\Wallet\Support\Money::format($course->price, $course->currency) }}</td>
                            <td class="num">{{ number_format($course->students_count) }}</td>
                            <td class="num">{{ number_format($course->rating_avg, 1) }} ({{ number_format($course->reviews_count) }})</td>
                            <td>
                                @if ($course->is_published)
                                    <span class="badge is-green">Published</span>
                                @else
                                    <span class="badge is-gray">Draft</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">This instructor has not created a course yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Recent enrollments</h2>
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
                    @forelse ($enrollments as $enrollment)
                        <tr>
                            <td>
                                @if ($enrollment->user)
                                    <div class="cell-main"><a href="{{ route('admin.users.show', $enrollment->user_id) }}">{{ $enrollment->user->displayName() }}</a></div>
                                @else
                                    <span class="badge is-gray">Deleted member</span>
                                @endif
                            </td>
                            <td class="cell-sub">{{ $enrollment->course?->title ?? 'Deleted course' }}</td>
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
