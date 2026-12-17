<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Learning\Models\Course;
use App\Modules\Learning\Models\CourseEnrollment;
use App\Modules\Learning\Models\CourseReview;
use App\Modules\Learning\Models\InstructorProfile;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminLearningController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(Request $request): View
    {
        $stats = [
            'courses' => Course::query()->count(),
            'published' => Course::query()->where('is_published', true)->count(),
            'draft' => Course::query()->where('is_published', false)->count(),
            'featured' => Course::query()->where('is_featured', true)->count(),
            'instructors' => InstructorProfile::query()->count(),
            'enrollments' => CourseEnrollment::query()->count(),
            'completed' => CourseEnrollment::query()->whereNotNull('completed_at')->count(),
            'revenue' => (int) CourseEnrollment::query()->sum('price_paid'),
            'reviews' => CourseReview::query()->count(),
            'rating' => round((float) Course::query()->avg('rating_avg'), 2),
        ];

        $series = $this->dailySeries($request, 'course_enrollments', 'created_at', 'COUNT(*)', 14);

        $recentCourses = Course::query()
            ->with('instructor')
            ->latest('id')
            ->limit(6)
            ->get();

        $topCourses = Course::query()
            ->with('instructor')
            ->orderByDesc('students_count')
            ->orderByDesc('rating_avg')
            ->limit(5)
            ->get();

        $recentEnrollments = CourseEnrollment::query()
            ->with(['course', 'user'])
            ->latest('id')
            ->limit(8)
            ->get();

        return view('admin.learning.index', compact(
            'stats',
            'series',
            'recentCourses',
            'topCourses',
            'recentEnrollments',
        ));
    }

    public function courses(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $category = (string) $request->query('category', 'all');
        $level = (string) $request->query('level', 'all');
        $state = (string) $request->query('state', 'all');

        if (! in_array($category, Course::CATEGORIES, true)) {
            $category = 'all';
        }

        if (! in_array($level, Course::LEVELS, true)) {
            $level = 'all';
        }

        if (! in_array($state, ['all', 'published', 'draft', 'featured', 'trashed'], true)) {
            $state = 'all';
        }

        [$sort] = $this->resolveSort($request, [
            'newest' => 'id',
            'oldest' => 'id',
            'popular' => 'students_count',
            'rating' => 'rating_avg',
            'revenue' => 'enrollments_sum_price_paid',
            'price' => 'price',
        ], 'newest');

        $courses = Course::query()
            ->with('instructor')
            ->withCount('enrollments')
            ->withSum('enrollments as revenue', 'price_paid')
            ->when($state === 'published', fn (Builder $query) => $query->where('is_published', true))
            ->when($state === 'draft', fn (Builder $query) => $query->where('is_published', false))
            ->when($state === 'featured', fn (Builder $query) => $query->where('is_featured', true))
            ->when($state === 'trashed', fn (Builder $query) => $query->onlyTrashed())
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('title', 'like', "%{$search}%")
                        ->orWhere('subtitle', 'like', "%{$search}%")
                        ->orWhere('slug', 'like', "%{$search}%")
                        ->orWhereHas('instructor', fn (Builder $instructor) => $instructor->matchingSearch($search));
                });
            })
            ->when($category !== 'all', fn (Builder $query) => $query->where('category', $category))
            ->when($level !== 'all', fn (Builder $query) => $query->where('level', $level));

        $courses = $this->applyDateRange($courses, $request, 'created_at')
            ->when($sort === 'oldest', fn (Builder $query) => $query->orderBy('id'))
            ->when($sort === 'popular', fn (Builder $query) => $query->orderByDesc('students_count'))
            ->when($sort === 'rating', fn (Builder $query) => $query->orderByDesc('rating_avg'))
            ->when($sort === 'revenue', fn (Builder $query) => $query->orderByDesc('revenue'))
            ->when($sort === 'price', fn (Builder $query) => $query->orderByDesc('price'))
            ->when($sort === 'newest', fn (Builder $query) => $query->orderByDesc('id'))
            ->paginate(100)
            ->withQueryString();

        $stats = [
            'total' => Course::query()->count(),
            'published' => Course::query()->where('is_published', true)->count(),
            'draft' => Course::query()->where('is_published', false)->count(),
            'featured' => Course::query()->where('is_featured', true)->count(),
        ];

        return view('admin.learning.courses', compact(
            'courses',
            'search',
            'category',
            'level',
            'state',
            'sort',
            'stats',
        ));
    }

    public function showCourse(Course $course): View
    {
        $course->load([
            'instructor.instructorProfile',
            'sections.lessons',
            'reviews.user',
            'enrollments.user',
        ]);

        $revenue = (int) $course->enrollments->sum('price_paid');
        $completed = $course->enrollments->whereNotNull('completed_at')->count();
        $averageProgress = (int) round((float) $course->enrollments->avg('progress_percent'));

        return view('admin.learning.course', compact(
            'course',
            'revenue',
            'completed',
            'averageProgress',
        ));
    }

    public function instructors(Request $request): View
    {
        $search = trim((string) $request->query('q'));

        $instructors = User::query()
            ->where(fn (Builder $query) => $query
                ->whereHas('instructorProfile')
                ->orWhereHas('taughtCourses'))
            ->with('instructorProfile')
            ->withCount(['taughtCourses', 'courseEnrollments'])
            ->withSum('courseEnrollments as revenue', 'price_paid')
            ->when($search !== '', fn (Builder $query) => $query->matchingSearch($search))
            ->orderByDesc('taught_courses_count')
            ->orderByDesc('course_enrollments_count')
            ->paginate(100)
            ->withQueryString();

        $stats = [
            'instructors' => InstructorProfile::query()->count(),
            'with_courses' => User::query()->whereHas('taughtCourses')->count(),
            'published' => Course::query()->where('is_published', true)->count(),
            'students' => CourseEnrollment::query()->distinct()->count('user_id'),
        ];

        return view('admin.learning.instructors', compact('instructors', 'search', 'stats'));
    }

    public function showInstructor(User $user): View
    {
        abort_unless(
            $user->instructorProfile()->exists() || $user->taughtCourses()->exists(),
            404,
        );

        $user->load('instructorProfile');

        $courses = $user->taughtCourses()
            ->withCount('enrollments')
            ->withSum('enrollments as revenue', 'price_paid')
            ->orderByDesc('id')
            ->get();

        $enrollments = CourseEnrollment::query()
            ->whereIn('course_id', $courses->pluck('id'))
            ->with(['course', 'user'])
            ->latest('id')
            ->limit(20)
            ->get();

        $revenue = (int) $courses->sum('revenue');
        $students = (int) $courses->sum('enrollments_count');

        return view('admin.learning.instructor', compact(
            'user',
            'courses',
            'enrollments',
            'revenue',
            'students',
        ));
    }

    public function enrollments(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $status = (string) $request->query('status', 'all');

        if (! in_array($status, ['all', 'active', 'completed', 'paid', 'free'], true)) {
            $status = 'all';
        }

        $enrollments = CourseEnrollment::query()
            ->with(['course.instructor', 'user'])
            ->when($status === 'active', fn (Builder $query) => $query->whereNull('completed_at'))
            ->when($status === 'completed', fn (Builder $query) => $query->whereNotNull('completed_at'))
            ->when($status === 'paid', fn (Builder $query) => $query->where('price_paid', '>', 0))
            ->when($status === 'free', fn (Builder $query) => $query->where('price_paid', 0))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->whereHas('course', fn (Builder $course) => $course
                        ->where('title', 'like', "%{$search}%"))
                        ->orWhereHas('user', fn (Builder $user) => $user->matchingSearch($search));
                });
            });

        $enrollments = $this->applyDateRange($enrollments, $request, 'created_at')
            ->latest('id')
            ->paginate(100)
            ->withQueryString();

        $stats = [
            'total' => CourseEnrollment::query()->count(),
            'active' => CourseEnrollment::query()->whereNull('completed_at')->count(),
            'completed' => CourseEnrollment::query()->whereNotNull('completed_at')->count(),
            'free' => CourseEnrollment::query()->where('price_paid', 0)->count(),
            'paid' => CourseEnrollment::query()->where('price_paid', '>', 0)->count(),
            'revenue' => (int) CourseEnrollment::query()->sum('price_paid'),
        ];

        return view('admin.learning.enrollments', compact('enrollments', 'search', 'status', 'stats'));
    }

    public function togglePublish(Request $request, Course $course, AuditLogger $audit): RedirectResponse
    {
        $publish = ! $course->is_published;

        $course->forceFill([
            'is_published' => $publish,
            'published_at' => $publish && $course->published_at === null ? now() : $course->published_at,
        ])->save();

        $audit->log('admin.course_published', $request->user(), $course, [
            'is_published' => $publish,
        ]);

        return back()->with('status', 'Course "'.$course->title.'" is now '.($publish ? 'published' : 'draft').'.');
    }

    public function toggleFeatured(Request $request, Course $course, AuditLogger $audit): RedirectResponse
    {
        $course->forceFill(['is_featured' => ! $course->is_featured])->save();

        $audit->log('admin.course_featured', $request->user(), $course, [
            'is_featured' => $course->is_featured,
        ]);

        return back()->with('status', 'Course "'.$course->title.'" '.($course->is_featured ? 'featured' : 'unfeatured').'.');
    }

    public function destroyCourse(Request $request, Course $course, AuditLogger $audit): RedirectResponse
    {
        $id = $course->id;
        $title = $course->title;

        $course->delete();

        $audit->log('admin.course_deleted', $request->user(), null, [
            'course_id' => $id,
            'title' => $title,
        ]);

        return redirect()
            ->route('admin.learning.courses')
            ->with('status', 'Course "'.$title.'" deleted.');
    }

    public function restoreCourse(Request $request, int $course, AuditLogger $audit): RedirectResponse
    {
        $model = Course::withTrashed()->findOrFail($course);
        $model->restore();

        $audit->log('admin.course_restored', $request->user(), $model);

        return redirect()
            ->route('admin.learning.courses.show', $model)
            ->with('status', 'Course "'.$model->title.'" restored.');
    }

    public function exportCourses(Request $request, AuditLogger $audit): StreamedResponse
    {
        $rows = Course::query()
            ->with('instructor')
            ->withCount('enrollments')
            ->withSum('enrollments as revenue', 'price_paid')
            ->orderByDesc('id')
            ->cursor()
            ->map(fn (Course $course) => [
                $course->id,
                $course->title,
                $course->slug,
                $course->category,
                $course->level,
                $course->instructor?->displayName(),
                $course->price,
                $course->currency,
                $course->lessons_count,
                $course->students_count,
                $course->rating_avg,
                $course->reviews_count,
                $course->is_published ? 'published' : 'draft',
                $course->is_featured ? 'featured' : '',
                (int) $course->enrollments_count,
                (int) $course->revenue,
                optional($course->published_at)->toDateTimeString(),
                optional($course->created_at)->toDateTimeString(),
            ]);

        $audit->log('admin.courses_exported', $request->user());

        return $this->csvDownload(
            'atutu-courses-'.now()->format('Ymd-His').'.csv',
            ['ID', 'Title', 'Slug', 'Category', 'Level', 'Instructor', 'Price', 'Currency', 'Lessons', 'Students', 'Rating', 'Reviews', 'State', 'Featured', 'Enrollments', 'Revenue', 'Published', 'Created'],
            $rows,
        );
    }

    public function exportEnrollments(Request $request, AuditLogger $audit): StreamedResponse
    {
        $rows = CourseEnrollment::query()
            ->with(['course', 'user'])
            ->orderByDesc('id')
            ->cursor()
            ->map(fn (CourseEnrollment $enrollment) => [
                $enrollment->id,
                $enrollment->course?->title,
                $enrollment->user?->displayName(),
                $enrollment->user?->phone,
                $enrollment->price_paid,
                $enrollment->currency,
                $enrollment->progress_percent,
                $enrollment->completed_at === null ? 'active' : 'completed',
                optional($enrollment->enrolled_at)->toDateTimeString(),
                optional($enrollment->completed_at)->toDateTimeString(),
                optional($enrollment->created_at)->toDateTimeString(),
            ]);

        $audit->log('admin.course_enrollments_exported', $request->user());

        return $this->csvDownload(
            'atutu-course-enrollments-'.now()->format('Ymd-His').'.csv',
            ['ID', 'Course', 'Student', 'Phone', 'Price paid', 'Currency', 'Progress %', 'Status', 'Enrolled', 'Completed', 'Created'],
            $rows,
        );
    }
}
