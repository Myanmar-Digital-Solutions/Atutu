@php
    $learningCourseCount = \App\Modules\Learning\Models\Course::query()->where('is_published', true)->count();
    $learningInstructorCount = \App\Modules\Learning\Models\InstructorProfile::query()->count();
    $learningEnrollmentCount = \App\Modules\Learning\Models\CourseEnrollment::query()
        ->whereNull('completed_at')
        ->count();

    $learningTabs = [
        ['route' => 'admin.learning.index', 'label' => 'Overview', 'active' => request()->routeIs('admin.learning.index'), 'count' => null],
        ['route' => 'admin.learning.courses', 'label' => 'Courses', 'active' => request()->routeIs(['admin.learning.courses', 'admin.learning.courses.show']), 'count' => $learningCourseCount],
        ['route' => 'admin.learning.instructors', 'label' => 'Instructors', 'active' => request()->routeIs(['admin.learning.instructors', 'admin.learning.instructors.show']), 'count' => $learningInstructorCount],
        ['route' => 'admin.learning.enrollments', 'label' => 'Enrollments', 'active' => request()->routeIs('admin.learning.enrollments'), 'count' => $learningEnrollmentCount],
        ['route' => 'admin.learning.settings', 'label' => 'Settings', 'active' => request()->routeIs('admin.learning.settings'), 'count' => null],
    ];
@endphp

<nav class="tabs" aria-label="Learning sections">
    @foreach ($learningTabs as $tab)
        <a class="tab {{ $tab['active'] ? 'is-active' : '' }}" href="{{ route($tab['route']) }}">
            {{ $tab['label'] }}
            @if ($tab['count'] !== null && (int) $tab['count'] > 0)
                <span class="tab-count">{{ number_format((int) $tab['count']) }}</span>
            @endif
        </a>
    @endforeach
</nav>
