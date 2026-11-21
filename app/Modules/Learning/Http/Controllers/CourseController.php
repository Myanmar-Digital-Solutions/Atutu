<?php

namespace App\Modules\Learning\Http\Controllers;

use App\Modules\Learning\Http\Resources\CourseResource;
use App\Modules\Learning\Http\Resources\CourseReviewResource;
use App\Modules\Learning\Models\Course;
use App\Modules\Learning\Models\CourseEnrollment;
use App\Modules\Learning\Models\CourseLessonProgress;
use App\Modules\Learning\Models\CourseReview;
use App\Modules\Learning\Services\LearningService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class CourseController extends Controller
{
    public function meta(Request $request, LearningService $service): JsonResponse
    {
        return response()->json([
            'data' => [
                'currency' => $service->currency(),
                'platform_fee_percent' => $service->platformFeePercent(),
                'max_price' => $service->maxPrice(),
                'categories' => array_map(
                    fn (string $category) => ['value' => $category, 'label' => Str::headline($category)],
                    Course::CATEGORIES,
                ),
                'levels' => array_map(
                    fn (string $level) => ['value' => $level, 'label' => Str::headline($level)],
                    Course::LEVELS,
                ),
            ],
        ]);
    }

    public function index(Request $request, LearningService $service): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', Rule::in(Course::CATEGORIES)],
            'level' => ['nullable', Rule::in(Course::LEVELS)],
            'price' => ['nullable', Rule::in(['free', 'paid'])],
            'featured' => ['nullable', 'boolean'],
            'sort' => ['nullable', Rule::in(['popular', 'newest', 'rating', 'price_low', 'price_high'])],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $viewer = $request->user();

        $query = Course::query()
            ->published()
            ->with(['instructor.instructorProfile', 'business'])
            ->withExists([
                'enrollments as is_enrolled' => fn (Builder $query) => $query
                    ->where('user_id', $viewer->id),
            ]);

        if (isset($validated['q']) && trim($validated['q']) !== '') {
            $term = '%'.addcslashes(trim($validated['q']), '%_\\').'%';
            $query->where(function (Builder $query) use ($term): void {
                $query->where('title', 'like', $term)
                    ->orWhere('subtitle', 'like', $term)
                    ->orWhere('description', 'like', $term);
            });
        }

        if (isset($validated['category'])) {
            $query->where('category', $validated['category']);
        }

        if (isset($validated['level'])) {
            $query->where('level', $validated['level']);
        }

        if (isset($validated['price'])) {
            if ($validated['price'] === 'free') {
                $query->where('price', '<=', 0);
            } else {
                $query->where('price', '>', 0);
            }
        }

        if (array_key_exists('featured', $validated)) {
            $query->where('is_featured', filter_var($validated['featured'], FILTER_VALIDATE_BOOLEAN));
        }

        if (isset($validated['before_id'])) {
            $query->where('id', '<', (int) $validated['before_id']);
        }

        $query->orderByDesc('is_featured');

        match ($validated['sort'] ?? 'popular') {
            'newest' => $query->orderByDesc('published_at')->orderByDesc('id'),
            'rating' => $query->orderByDesc('rating_avg')->orderByDesc('reviews_count'),
            'price_low' => $query->orderBy('price')->orderByDesc('id'),
            'price_high' => $query->orderByDesc('price')->orderByDesc('id'),
            default => $query->orderByDesc('students_count')->orderByDesc('rating_avg'),
        };

        $limit = (int) ($validated['limit'] ?? $service->listLimit());

        $courses = $query->limit($limit + 1)->get();

        $hasMore = $courses->count() > $limit;

        return response()->json([
            'data' => $courses
                ->take($limit)
                ->map(fn (Course $course) => (new CourseResource($course))->resolve($request))
                ->values()
                ->all(),
            'has_more' => $hasMore,
            'currency' => $service->currency(),
        ]);
    }

    public function show(Request $request, Course $course): JsonResponse
    {
        $viewer = $request->user();

        abort_unless($course->isVisibleTo($viewer), 404);

        $course->load(['instructor.instructorProfile', 'sections.lessons', 'business']);

        $enrollment = CourseEnrollment::query()
            ->with('certificate')
            ->where('course_id', $course->id)
            ->where('user_id', $viewer->id)
            ->first();

        $isOwner = $course->isOwnedBy($viewer);
        $canWatch = $isOwner || $enrollment !== null;

        $completion = $enrollment === null
            ? collect()
            : CourseLessonProgress::query()
                ->where('course_enrollment_id', $enrollment->id)
                ->get()
                ->keyBy('course_lesson_id');

        foreach ($course->sections as $section) {
            foreach ($section->lessons as $lesson) {
                $lesson->setAttribute('unlocked', $canWatch || $lesson->is_preview);
                $lesson->setAttribute('is_completed', $completion->has($lesson->id) && $completion[$lesson->id]->completed_at !== null);
                $lesson->setAttribute('watched_seconds', (int) ($completion[$lesson->id]->watched_seconds ?? 0));
            }
        }

        $course->setAttribute('is_enrolled', $enrollment !== null);
        $course->setAttribute('progress_percent', (int) ($enrollment->progress_percent ?? 0));
        $course->setAttribute('last_lesson_id', $enrollment?->last_lesson_id);
        $course->setAttribute('completed_at', $enrollment?->completed_at);
        $course->setAttribute('certificate', $enrollment?->certificate);
        $course->setAttribute('my_review', CourseReview::query()
            ->with('user')
            ->where('course_id', $course->id)
            ->where('user_id', $viewer->id)
            ->first());

        return response()->json([
            'data' => (new CourseResource($course))->resolve($request),
        ]);
    }

    public function reviews(Request $request, Course $course): JsonResponse
    {
        abort_unless($course->isVisibleTo($request->user()), 404);

        $validated = $request->validate([
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = (int) ($validated['limit'] ?? 20);

        $query = CourseReview::query()
            ->with('user')
            ->where('course_id', $course->id);

        if (isset($validated['before_id'])) {
            $query->where('id', '<', (int) $validated['before_id']);
        }

        $reviews = $query->latest('id')->limit($limit + 1)->get();

        return response()->json([
            'data' => $reviews
                ->take($limit)
                ->map(fn (CourseReview $review) => (new CourseReviewResource($review))->resolve($request))
                ->values()
                ->all(),
            'has_more' => $reviews->count() > $limit,
            'summary' => [
                'rating_avg' => round((float) $course->rating_avg, 2),
                'reviews_count' => (int) $course->reviews_count,
            ],
        ]);
    }
}
