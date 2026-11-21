<?php

namespace App\Modules\Learning\Http\Controllers;

use App\Modules\Learning\Http\Resources\CourseResource;
use App\Modules\Learning\Http\Resources\CourseReviewResource;
use App\Modules\Learning\Http\Resources\EnrollmentResource;
use App\Modules\Learning\Models\Course;
use App\Modules\Learning\Models\CourseEnrollment;
use App\Modules\Learning\Models\CourseLesson;
use App\Modules\Learning\Models\CourseLessonProgress;
use App\Modules\Learning\Models\CourseReview;
use App\Modules\Learning\Services\LearningService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EnrollmentController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $enrollments = CourseEnrollment::query()
            ->where('user_id', $request->user()->id)
            ->with([
                'course' => fn ($query) => $query->where('is_published', true),
                'course.instructor.instructorProfile',
                'certificate',
            ])
            ->latest('id')
            ->get()
            ->filter(fn (CourseEnrollment $enrollment) => $enrollment->course !== null)
            ->values();

        return response()->json([
            'data' => $enrollments
                ->map(fn (CourseEnrollment $enrollment) => (new EnrollmentResource($enrollment))->resolve($request))
                ->all(),
        ]);
    }

    public function store(Request $request, Course $course, LearningService $service): JsonResponse
    {
        abort_unless($course->isVisibleTo($request->user()), 404);

        [$enrollment, $created] = $service->enroll($request->user(), $course);

        $enrollment->load([
            'course' => fn ($query) => $query->with('instructor.instructorProfile'),
            'certificate',
        ]);

        if ($enrollment->course !== null) {
            $enrollment->course->setAttribute('is_enrolled', true);
            $enrollment->course->setAttribute('progress_percent', (int) $enrollment->progress_percent);
            $enrollment->course->setAttribute('last_lesson_id', $enrollment->last_lesson_id);
            $enrollment->course->setAttribute('completed_at', $enrollment->completed_at);
        }

        $payload = (new EnrollmentResource($enrollment))->resolve($request);
        $payload['already_enrolled'] = ! $created;

        return response()->json([
            'data' => $payload,
        ], $created ? 201 : 200);
    }

    public function learn(Request $request, Course $course): JsonResponse
    {
        $viewer = $request->user();

        abort_unless($course->isVisibleTo($viewer), 404);

        $enrollment = CourseEnrollment::query()
            ->with('certificate')
            ->where('course_id', $course->id)
            ->where('user_id', $viewer->id)
            ->first();

        abort_if($enrollment === null && ! $course->isOwnedBy($viewer), 403);

        $course->load(['instructor.instructorProfile', 'sections.lessons', 'business']);

        $progress = $enrollment === null
            ? collect()
            : CourseLessonProgress::query()
                ->where('course_enrollment_id', $enrollment->id)
                ->get()
                ->keyBy('course_lesson_id');

        foreach ($course->sections as $section) {
            foreach ($section->lessons as $lesson) {
                $lesson->setAttribute('unlocked', true);
                $lesson->setAttribute('is_completed', $progress->has($lesson->id) && $progress[$lesson->id]->completed_at !== null);
                $lesson->setAttribute('watched_seconds', (int) ($progress[$lesson->id]->watched_seconds ?? 0));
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
            'data' => [
                'course' => (new CourseResource($course))->resolve($request),
                'enrollment' => $enrollment === null
                    ? null
                    : (new EnrollmentResource($enrollment))->resolve($request),
                'completed_lesson_ids' => $progress
                    ->filter(fn (CourseLessonProgress $row) => $row->completed_at !== null)
                    ->keys()
                    ->values()
                    ->all(),
            ],
        ]);
    }

    public function progress(Request $request, Course $course, LearningService $service): JsonResponse
    {
        $validated = $request->validate([
            'lesson_id' => ['required', 'integer'],
            'completed' => ['nullable', 'boolean'],
            'watched_seconds' => ['nullable', 'integer', 'min:0', 'max:100000'],
        ]);

        $enrollment = CourseEnrollment::query()
            ->where('course_id', $course->id)
            ->where('user_id', $request->user()->id)
            ->first();

        abort_if($enrollment === null, 403);

        $lesson = CourseLesson::query()
            ->where('course_id', $course->id)
            ->findOrFail((int) $validated['lesson_id']);

        $enrollment = $service->updateProgress(
            $enrollment,
            $lesson,
            array_key_exists('completed', $validated) ? (bool) $validated['completed'] : null,
            (int) ($validated['watched_seconds'] ?? 0),
        );

        return response()->json([
            'data' => (new EnrollmentResource($enrollment))->resolve($request),
        ]);
    }

    public function storeReview(Request $request, Course $course, LearningService $service): JsonResponse
    {
        $validated = $request->validate([
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'comment' => ['nullable', 'string', 'max:4000'],
        ]);

        $review = $service->review(
            $request->user(),
            $course,
            (int) $validated['rating'],
            $validated['comment'] ?? null,
        );

        return response()->json([
            'data' => (new CourseReviewResource($review))->resolve($request),
            'summary' => [
                'rating_avg' => round((float) $course->fresh()->rating_avg, 2),
                'reviews_count' => (int) $course->fresh()->reviews_count,
            ],
        ], $review->wasRecentlyCreated ? 201 : 200);
    }

    public function destroyReview(Request $request, Course $course, LearningService $service): JsonResponse
    {
        $review = CourseReview::query()
            ->where('course_id', $course->id)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();

        $service->deleteReview($course, $review);

        return response()->json([
            'summary' => [
                'rating_avg' => round((float) $course->fresh()->rating_avg, 2),
                'reviews_count' => (int) $course->fresh()->reviews_count,
            ],
        ]);
    }
}
