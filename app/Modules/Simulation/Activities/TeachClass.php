<?php

namespace App\Modules\Simulation\Activities;

use App\Modules\Learning\Models\Course;
use App\Modules\Learning\Models\CourseEnrollment;
use App\Modules\Learning\Services\LearningService;
use App\Modules\Simulation\Activities\Concerns\Townsquare;
use App\Modules\Simulation\Models\SimAction;
use App\Modules\Simulation\Models\SimCitizen;
use App\Modules\Simulation\Support\ActivityOutcome;
use App\Modules\Simulation\Support\Needs;
use App\Modules\Simulation\Support\SimContext;

/**
 * A teacher, tutor or dhamma preacher runs a class: their published course
 * exists, and today a neighbour enrols in it.
 *
 * Enrolment moves the money inside the learning service — student debited,
 * instructor credited — so this activity reports no amount of its own.
 */
class TeachClass extends SimActivity
{
    use Townsquare;

    /** @var array<string, list<string>> */
    private const COURSES = [
        'teacher' => [
            'Matriculation maths made simple',
            'Grade 10 physics foundations',
            'Myanmar essay writing workshop',
        ],
        'private tutor' => [
            'English speaking for everyday life',
            'Homework help: maths and English',
        ],
        'dhamma preacher' => [
            'Everyday dhamma for busy people',
            'Mindfulness and metta practice',
        ],
    ];

    /** @var array<string, string> */
    private const CATEGORIES = [
        'teacher' => Course::CATEGORY_DEVELOPMENT,
        'private tutor' => Course::CATEGORY_PERSONAL_DEVELOPMENT,
        'dhamma preacher' => Course::CATEGORY_PERSONAL_DEVELOPMENT,
    ];

    public function __construct(private readonly LearningService $learning) {}

    public function key(): string
    {
        return 'work.teach.class';
    }

    public function title(): string
    {
        return 'teach a class';
    }

    public function category(): string
    {
        return SimAction::CATEGORY_WORK;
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
        return ['teacher', 'private tutor', 'dhamma preacher'];
    }

    public function earns(): bool
    {
        return true;
    }

    public function minutes(): int
    {
        return 60;
    }

    /**
     * @return array<string, float>
     */
    public function satisfies(): array
    {
        return [Needs::MONEY => 10, Needs::SOCIAL => 6, Needs::GROWTH => 6];
    }

    /**
     * @return array<string, float>
     */
    public function traits(): array
    {
        return ['social' => .8, 'curious' => .7];
    }

    public function hours(): array
    {
        return [[9, 12], [13, 19]];
    }

    public function estimateGain(SimCitizen $citizen, SimContext $ctx): int
    {
        return 30000;
    }

    public function blocked(SimCitizen $citizen, SimContext $ctx): ?string
    {
        if ($this->usedToday($citizen, $ctx) >= 1) {
            return 'One class a day.';
        }

        if ($this->friend($citizen, $ctx)?->user === null) {
            return 'No neighbour wants lessons.';
        }

        return null;
    }

    public function perform(SimCitizen $citizen, SimContext $ctx): ActivityOutcome
    {
        $student = $this->friend($citizen, $ctx);

        if ($student?->user === null || $citizen->user === null) {
            return ActivityOutcome::skipped($this->title(), 'No one to teach.');
        }

        $profession = (string) $citizen->personaValue('profession', 'teacher');
        $course = $this->course($citizen);

        if ($course === null) {
            $course = $this->createCourse($citizen, $ctx, $profession);
        }

        [$enrollment, $isNew] = $this->learning->enroll($student->user, $course);

        if (! $isNew) {
            return ActivityOutcome::skipped($this->title(), $student->user->displayName().' is already enrolled.');
        }

        return ActivityOutcome::acted(
            title: 'taught '.$student->user->displayName().' in '.$course->title,
            entityType: CourseEnrollment::class,
            entityId: $enrollment->id,
            counterpartyUserId: $student->user_id,
            durationMinutes: $this->minutes(),
            satisfied: $this->satisfies(),
            metadata: [
                'course' => $course->title,
                'student' => $student->user->displayName(),
                'fee' => (int) $course->price,
            ],
        );
    }

    private function course(SimCitizen $citizen): ?Course
    {
        return Course::query()
            ->where('user_id', $citizen->user?->id)
            ->where('is_published', true)
            ->latest('id')
            ->first();
    }

    private function createCourse(SimCitizen $citizen, SimContext $ctx, string $profession): Course
    {
        $titles = self::COURSES[$profession] ?? self::COURSES['teacher'];
        $title = (string) ($ctx->rng->pick('course', $titles) ?? 'Evening study circle');

        $course = $this->learning->createCourse($citizen->user, [
            'title' => $title,
            'subtitle' => 'Small group classes in '.((string) $citizen->personaValue('home_area', 'Yangon')).'.',
            'description' => 'Weekly classes with homework support, held in person and followed up in chat.',
            'category' => self::CATEGORIES[$profession] ?? Course::CATEGORY_PERSONAL_DEVELOPMENT,
            'level' => Course::LEVEL_ALL,
            'language' => 'my',
            'price' => $ctx->rng->between('course-price', 20000, 50000),
            'outcomes' => ['Understand the basics with confidence', 'Practice with real exercises', 'Ask questions any time'],
            'requirements' => ['A notebook and a pen'],
            'audience' => ['Students', 'Anyone curious'],
        ]);

        $section = $this->learning->addSection($course, ['title' => 'Getting started']);

        $this->learning->addLesson($section, [
            'title' => 'Welcome and how the class works',
            'description' => 'What we cover, how homework is checked and how to reach me.',
            'duration_seconds' => 600,
            'is_preview' => true,
        ]);

        $this->learning->addLesson($section, [
            'title' => 'First lesson',
            'duration_seconds' => 1800,
        ]);

        return $this->learning->publish($course);
    }
}
