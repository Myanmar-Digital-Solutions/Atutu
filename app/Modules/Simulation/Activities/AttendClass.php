<?php

namespace App\Modules\Simulation\Activities;

use App\Modules\Learning\Models\Course;
use App\Modules\Learning\Models\CourseEnrollment;
use App\Modules\Learning\Models\CourseLesson;
use App\Modules\Learning\Models\CourseLessonProgress;
use App\Modules\Learning\Services\LearningService;
use App\Modules\Simulation\Activities\Concerns\Townsquare;
use App\Modules\Simulation\Models\SimAction;
use App\Modules\Simulation\Models\SimCitizen;
use App\Modules\Simulation\Support\ActivityOutcome;
use App\Modules\Simulation\Support\Needs;
use App\Modules\Simulation\Support\SimContext;

/**
 * A student buys a seat in somebody else's class and does the next lesson.
 *
 * This is the town's one clearly unpaid errand of the mind: the fee leaves the
 * student's wallet and lands with the teacher, so `estimateCost()` carries the real
 * price of the course and the money guard — not this class — decides whether the
 * term is affordable. The neighbour who teaches is whoever happens to have a course
 * published, which is how a town of specialists actually pays for its teachers.
 */
class AttendClass extends SimActivity
{
    use Townsquare;

    public function __construct(private readonly LearningService $learning) {}

    public function key(): string
    {
        return 'learn.class.attend';
    }

    public function title(): string
    {
        return 'attend a class';
    }

    public function category(): string
    {
        return SimAction::CATEGORY_LEISURE;
    }

    public function module(): ?string
    {
        return 'learning';
    }

    /**
     * @return list<string>
     */
    public function professions(): array
    {
        return ['student'];
    }

    public function minutes(): int
    {
        return 90;
    }

    /**
     * @return array<string, float>
     */
    public function satisfies(): array
    {
        return [Needs::GROWTH => 22, Needs::SOCIAL => 8, Needs::LEISURE => 6];
    }

    /**
     * @return array<string, float>
     */
    public function traits(): array
    {
        return ['curious' => .85, 'social' => .6];
    }

    /**
     * @return list<array{0: int, 1: int}>
     */
    public function hours(): array
    {
        return [[8, 20]];
    }

    public function estimateCost(SimCitizen $citizen, SimContext $ctx): int
    {
        return (int) ($this->course($citizen, $ctx)?->price ?? 0);
    }

    public function blocked(SimCitizen $citizen, SimContext $ctx): ?string
    {
        if ($this->usedToday($citizen, $ctx) >= 1) {
            return 'One class a day is plenty.';
        }

        return $this->course($citizen, $ctx) === null
            ? 'No open class is left for them to join.'
            : null;
    }

    public function perform(SimCitizen $citizen, SimContext $ctx): ActivityOutcome
    {
        $course = $this->course($citizen, $ctx);

        if ($course === null || $citizen->user === null) {
            return ActivityOutcome::skipped($this->title(), 'Nothing was running this term.');
        }

        [$enrollment, $isNew] = $this->learning->enroll($citizen->user, $course);

        if (! $isNew) {
            return ActivityOutcome::skipped($this->title(), 'Already on that course.');
        }

        $lesson = $this->nextLesson($enrollment);

        if ($lesson === null) {
            return ActivityOutcome::skipped($this->title(), 'There was no lesson to open.');
        }

        $enrollment = $this->learning->updateProgress(
            $enrollment,
            $lesson,
            completed: true,
            watchedSeconds: max(60, (int) $lesson->duration_seconds),
        );

        return ActivityOutcome::acted(
            title: 'joined '.$course->title,
            entityType: CourseEnrollment::class,
            entityId: $enrollment->id,
            counterpartyUserId: (int) $course->user_id,
            durationMinutes: $this->minutes(),
            satisfied: $this->satisfies() + [Needs::ENERGY => -8],
            metadata: [
                'course' => $course->title,
                'lesson' => $lesson->title,
                'teacher' => $course->instructor?->displayName(),
                'fee' => (int) $course->price,
                'progress' => (int) $enrollment->progress_percent,
            ],
        );
    }

    /**
     * A published course in town this student is not already on.
     *
     * The pick is memoised for the tick because the scorer asks for the price before
     * the engine asks whether the class is possible, and both must mean the same
     * course — otherwise the money guard would budget for one class and the citizen
     * would pay for another.
     */
    private function course(SimCitizen $citizen, SimContext $ctx): ?Course
    {
        return $ctx->memo('course:'.$citizen->id, function () use ($citizen, $ctx): ?Course {
            $teachers = $this->neighbours($ctx);

            if ($citizen->user === null || $teachers === []) {
                return null;
            }

            $ids = Course::query()
                ->published()
                ->whereIn('user_id', $teachers)
                ->where('user_id', '!=', $citizen->user_id)
                ->whereDoesntHave('enrollments', fn ($query) => $query->where('user_id', $citizen->user_id))
                ->orderByDesc('id')
                ->limit(8)
                ->pluck('id')
                ->all();

            $id = $ctx->rng->pick('course', $ids);

            return $id === null ? null : Course::query()->with('instructor')->find($id);
        });
    }

    /**
     * The first lesson on the course the student has not finished yet.
     */
    private function nextLesson(CourseEnrollment $enrollment): ?CourseLesson
    {
        $done = CourseLessonProgress::query()
            ->where('course_enrollment_id', $enrollment->id)
            ->whereNotNull('completed_at')
            ->pluck('course_lesson_id')
            ->all();

        return CourseLesson::query()
            ->where('course_id', $enrollment->course_id)
            ->whereNotIn('id', $done)
            ->orderBy('position')
            ->orderBy('id')
            ->first();
    }
}
