<?php

namespace App\Modules\Learning\Services;

use App\Modules\Learning\Models\Course;
use App\Modules\Learning\Models\CourseEnrollment;
use App\Modules\Learning\Models\CourseLesson;
use App\Modules\Learning\Models\CourseLessonProgress;
use App\Modules\Learning\Models\CourseReview;
use App\Modules\Learning\Models\CourseSection;
use App\Modules\Learning\Models\InstructorProfile;
use App\Modules\Memberships\Models\LoyaltyTransaction;
use App\Modules\Memberships\Services\LoyaltyService;
use App\Modules\MiniApps\Models\Business;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LearningService
{
    public function __construct(
        private readonly WalletService $wallets,
        private readonly PaymentService $payments,
        private readonly NotificationService $notifications,
        private readonly CertificateService $certificates,
        private readonly LoyaltyService $loyalty,
    ) {}

    public function currency(): string
    {
        return (string) config('atutu.learning.currency', 'MMK');
    }

    public function platformFeePercent(): int
    {
        return min(90, max(0, (int) config('atutu.learning.platform_fee_percent', 30)));
    }

    public function listLimit(): int
    {
        return max(1, (int) config('atutu.learning.list_limit', 30));
    }

    public function maxPrice(): int
    {
        return max(0, (int) config('atutu.learning.max_price', 10000000));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function createCourse(User $instructor, array $attributes): Course
    {
        InstructorProfile::query()->firstOrCreate(['user_id' => $instructor->id]);

        return Course::query()->create([
            'user_id' => $instructor->id,
            'business_id' => $this->resolveBusinessId($instructor->id, $attributes['business_id'] ?? null),
            'title' => $attributes['title'],
            'slug' => $this->uniqueSlug($attributes['title']),
            'subtitle' => $attributes['subtitle'] ?? null,
            'description' => $attributes['description'] ?? null,
            'category' => $attributes['category'],
            'level' => $attributes['level'],
            'language' => $attributes['language'] ?? 'en',
            'thumbnail_url' => $attributes['thumbnail_url'] ?? null,
            'promo_video_url' => $attributes['promo_video_url'] ?? null,
            'price' => (int) ($attributes['price'] ?? 0),
            'currency' => $this->currency(),
            'outcomes' => $this->cleanList($attributes['outcomes'] ?? []),
            'requirements' => $this->cleanList($attributes['requirements'] ?? []),
            'audience' => $this->cleanList($attributes['audience'] ?? []),
            'is_published' => false,
            'is_featured' => false,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function updateCourse(Course $course, array $attributes): Course
    {
        $values = $attributes;

        if (array_key_exists('outcomes', $values)) {
            $values['outcomes'] = $this->cleanList($values['outcomes']);
        }
        if (array_key_exists('requirements', $values)) {
            $values['requirements'] = $this->cleanList($values['requirements']);
        }
        if (array_key_exists('audience', $values)) {
            $values['audience'] = $this->cleanList($values['audience']);
        }
        if (array_key_exists('business_id', $values)) {
            $values['business_id'] = $this->resolveBusinessId(
                (int) $course->user_id,
                $values['business_id'],
            );
        }

        $course->fill($values)->save();

        return $course->refresh();
    }

    public function publish(Course $course): Course
    {
        $this->recomputeStats($course);

        if ($course->lessons_count < 1) {
            throw ValidationException::withMessages([
                'course' => ['Add at least one lesson before publishing this course.'],
            ]);
        }

        if (! $course->is_published) {
            $course->forceFill([
                'is_published' => true,
                'published_at' => now(),
            ])->save();
        }

        return $course->refresh();
    }

    public function unpublish(Course $course): Course
    {
        $course->forceFill(['is_published' => false])->save();

        return $course->refresh();
    }

    public function assertOwner(User $user, Course $course): void
    {
        abort_unless($course->isOwnedBy($user), 403);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function addSection(Course $course, array $attributes): CourseSection
    {
        $position = (int) ($attributes['position'] ?? (CourseSection::query()
            ->where('course_id', $course->id)
            ->max('position') + 1));

        return CourseSection::query()->create([
            'course_id' => $course->id,
            'title' => $attributes['title'],
            'position' => $position,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function updateSection(CourseSection $section, array $attributes): CourseSection
    {
        $section->fill($attributes)->save();

        return $section->refresh();
    }

    public function deleteSection(CourseSection $section): void
    {
        $course = $section->course;

        $section->delete();

        if ($course !== null) {
            $this->recomputeStats($course);
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function addLesson(CourseSection $section, array $attributes): CourseLesson
    {
        $position = (int) ($attributes['position'] ?? (CourseLesson::query()
            ->where('course_section_id', $section->id)
            ->max('position') + 1));

        $lesson = CourseLesson::query()->create([
            'course_id' => $section->course_id,
            'course_section_id' => $section->id,
            'title' => $attributes['title'],
            'description' => $attributes['description'] ?? null,
            'video_url' => $attributes['video_url'] ?? null,
            'duration_seconds' => (int) ($attributes['duration_seconds'] ?? 0),
            'is_preview' => (bool) ($attributes['is_preview'] ?? false),
            'position' => $position,
        ]);

        $this->recomputeStats($section->course);

        return $lesson;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function updateLesson(CourseLesson $lesson, array $attributes): CourseLesson
    {
        $lesson->fill($attributes)->save();

        $this->recomputeStats($lesson->course);

        return $lesson->refresh();
    }

    public function deleteLesson(CourseLesson $lesson): void
    {
        $course = $lesson->course;

        $lesson->delete();

        if ($course !== null) {
            $this->recomputeStats($course);
        }
    }

    public function recomputeStats(Course $course): Course
    {
        $lessons = CourseLesson::query()->where('course_id', $course->id);

        $course->forceFill([
            'lessons_count' => (clone $lessons)->count(),
            'total_duration_seconds' => (int) (clone $lessons)->sum('duration_seconds'),
        ])->save();

        return $course;
    }

    /**
     * @return array{0: CourseEnrollment, 1: bool}
     */
    public function enroll(User $user, Course $course): array
    {
        if (! $course->is_published) {
            throw ValidationException::withMessages([
                'course' => ['This course is not available for enrolment yet.'],
            ]);
        }

        $existing = CourseEnrollment::query()
            ->where('course_id', $course->id)
            ->where('user_id', $user->id)
            ->first();

        if ($existing !== null) {
            return [$existing, false];
        }

        try {
            return DB::transaction(function () use ($user, $course): array {
                /** @var Course $locked */
                $locked = Course::query()->whereKey($course->id)->lockForUpdate()->firstOrFail();

                $enrolled = CourseEnrollment::query()
                    ->where('course_id', $locked->id)
                    ->where('user_id', $user->id)
                    ->first();

                if ($enrolled !== null) {
                    return [$enrolled, false];
                }

                $price = $locked->isOwnedBy($user) ? 0 : $locked->price;
                $paymentId = null;

                if ($price > 0) {
                    if ($locked->user_id === null) {
                        throw ValidationException::withMessages([
                            'course' => ['This course cannot accept payments right now.'],
                        ]);
                    }

                    $this->wallets->debit(
                        $user,
                        $price,
                        WalletTransaction::REASON_COURSE_PURCHASE,
                        $locked,
                        'Course enrolment: '.$locked->title,
                        ['purpose' => 'course_enrolment', 'course_id' => $locked->id],
                    );

                    $payment = $this->payments->recordWalletCharge(
                        $user,
                        $price,
                        'Course enrolment: '.$locked->title,
                        $locked,
                        ['purpose' => 'course_enrolment', 'course_id' => $locked->id],
                    );

                    $paymentId = $payment->id;

                    $share = intdiv($price * (100 - $this->platformFeePercent()), 100);

                    if ($share > 0 && $locked->instructor !== null) {
                        $this->wallets->credit(
                            $locked->instructor,
                            $share,
                            WalletTransaction::REASON_COURSE_EARNING,
                            $locked,
                            'Course sale: '.$locked->title,
                            [
                                'purpose' => 'course_sale',
                                'course_id' => $locked->id,
                                'buyer_id' => $user->id,
                            ],
                        );
                    }

                    $this->wallets->recordCourseFee(
                        $price - $share,
                        $locked,
                        'Platform fee: '.$locked->title,
                        ['course_id' => $locked->id],
                    );
                }

                $enrollment = CourseEnrollment::query()->create([
                    'course_id' => $locked->id,
                    'user_id' => $user->id,
                    'payment_id' => $paymentId,
                    'price_paid' => $price,
                    'currency' => $locked->currency,
                    'progress_percent' => 0,
                    'enrolled_at' => now(),
                ]);

                $locked->increment('students_count');

                $this->loyalty->awardSpend(
                    $user,
                    $price,
                    LoyaltyTransaction::SOURCE_COURSE_ENROLLMENT,
                    (int) $enrollment->id,
                    'Course: '.$locked->title,
                );

                if ($locked->user_id !== null && $locked->user_id !== $user->id) {
                    $this->notifications->notify(
                        $locked->user_id,
                        'course.enrolled',
                        'New student enrolled',
                        $user->displayName().' enrolled in '.$locked->title.'.',
                        ['course_id' => $locked->id, 'user_id' => $user->id],
                    );
                }

                return [$enrollment, true];
            });
        } catch (UniqueConstraintViolationException) {
            $existing = CourseEnrollment::query()
                ->where('course_id', $course->id)
                ->where('user_id', $user->id)
                ->firstOrFail();

            return [$existing, false];
        }
    }

    public function enrollmentFor(User $user, Course $course): ?CourseEnrollment
    {
        return CourseEnrollment::query()
            ->where('course_id', $course->id)
            ->where('user_id', $user->id)
            ->first();
    }

    public function updateProgress(
        CourseEnrollment $enrollment,
        CourseLesson $lesson,
        ?bool $completed,
        int $watchedSeconds,
    ): CourseEnrollment {
        if ($lesson->course_id !== $enrollment->course_id) {
            throw ValidationException::withMessages([
                'lesson_id' => ['That lesson does not belong to this course.'],
            ]);
        }

        DB::transaction(function () use ($enrollment, $lesson, $completed, $watchedSeconds): void {
            $progress = CourseLessonProgress::query()->firstOrNew([
                'course_enrollment_id' => $enrollment->id,
                'course_lesson_id' => $lesson->id,
            ]);

            $progress->watched_seconds = max(
                (int) $progress->watched_seconds,
                max(0, $watchedSeconds),
                $completed === true ? (int) $lesson->duration_seconds : 0,
            );

            if ($completed === true && $progress->completed_at === null) {
                $progress->completed_at = now();
            } elseif ($completed === false) {
                $progress->completed_at = null;
            }

            $progress->save();

            $totalLessons = CourseLesson::query()
                ->where('course_id', $enrollment->course_id)
                ->count();

            $completedLessons = CourseLessonProgress::query()
                ->where('course_enrollment_id', $enrollment->id)
                ->whereNotNull('completed_at')
                ->count();

            $percent = $totalLessons === 0
                ? 0
                : (int) round($completedLessons / $totalLessons * 100);
            $percent = min(100, max(0, $percent));

            $enrollment->forceFill([
                'last_lesson_id' => $lesson->id,
                'progress_percent' => $percent,
                'completed_at' => $percent >= 100
                    ? ($enrollment->completed_at ?? now())
                    : null,
            ])->save();
        });

        $enrollment = $enrollment->refresh();

        if ($enrollment->completed_at !== null) {
            $enrollment->setRelation('certificate', $this->certificates->issueFor($enrollment));
        }

        return $enrollment;
    }

    public function review(User $user, Course $course, int $rating, ?string $comment): CourseReview
    {
        $enrolled = CourseEnrollment::query()
            ->where('course_id', $course->id)
            ->where('user_id', $user->id)
            ->exists();

        if (! $enrolled) {
            throw ValidationException::withMessages([
                'course' => ['Enrol in this course before leaving a review.'],
            ]);
        }

        $review = CourseReview::query()->updateOrCreate(
            ['course_id' => $course->id, 'user_id' => $user->id],
            ['rating' => $rating, 'comment' => $comment],
        );

        $this->refreshRating($course);

        return $review->refresh()->load('user');
    }

    public function deleteReview(Course $course, CourseReview $review): void
    {
        $review->delete();

        $this->refreshRating($course);
    }

    public function refreshRating(Course $course): void
    {
        $aggregate = CourseReview::query()
            ->where('course_id', $course->id)
            ->selectRaw('COUNT(*) as total, COALESCE(AVG(rating), 0) as average')
            ->first();

        $course->forceFill([
            'reviews_count' => (int) ($aggregate->total ?? 0),
            'rating_avg' => round((float) ($aggregate->average ?? 0), 2),
        ])->save();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function updateInstructorProfile(User $user, array $attributes): InstructorProfile
    {
        return InstructorProfile::query()->updateOrCreate(
            ['user_id' => $user->id],
            array_intersect_key($attributes, array_flip(['headline', 'bio', 'website'])),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function overview(User $user): array
    {
        $courses = Course::query()->where('user_id', $user->id);

        $earnings = (int) WalletTransaction::query()
            ->where('user_id', $user->id)
            ->where('reason', WalletTransaction::REASON_COURSE_EARNING)
            ->sum('amount');

        return [
            'courses_count' => (clone $courses)->count(),
            'published_count' => (clone $courses)->where('is_published', true)->count(),
            'students_count' => (int) (clone $courses)->sum('students_count'),
            'reviews_count' => (int) (clone $courses)->sum('reviews_count'),
            'earnings' => $earnings,
            'currency' => $this->currency(),
            'wallet' => $this->wallets->summary($user),
        ];
    }

    private function resolveBusinessId(int $userId, mixed $businessId): ?int
    {
        if ($businessId === null || $businessId === '') {
            return null;
        }

        $business = Business::query()
            ->whereKey((int) $businessId)
            ->whereHas('vendors', fn (Builder $query) => $query->where('user_id', $userId))
            ->first();

        if ($business === null) {
            abort(403, 'You do not manage this business.');
        }

        if (! $business->is_active) {
            throw ValidationException::withMessages([
                'business_id' => ['This business is not active.'],
            ]);
        }

        return $business->id;
    }

    private function uniqueSlug(string $title): string
    {
        $base = Str::slug($title);
        $base = $base === '' ? 'course' : $base;

        $slug = $base;
        $suffix = 2;

        while (Course::withTrashed()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$suffix;
            $suffix++;
        }

        return $slug;
    }

    /**
     * @param  mixed  $values
     * @return list<string>
     */
    private function cleanList(mixed $values): array
    {
        if (! is_array($values)) {
            return [];
        }

        return array_values(array_filter(array_map(
            fn ($value) => is_string($value) ? trim($value) : '',
            $values,
        ), fn (string $value) => $value !== ''));
    }
}
