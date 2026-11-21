<?php

namespace Tests\Feature;

use App\Modules\Learning\Models\Course;
use App\Modules\Memberships\Models\LoyaltyAccount;
use App\Modules\Learning\Models\CourseEnrollment;
use App\Modules\Learning\Models\CourseLesson;
use App\Modules\Learning\Models\CourseReview;
use App\Modules\Learning\Models\CourseSection;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LearningTest extends TestCase
{
    use RefreshDatabase;

    private function course(User $instructor, array $attributes = []): Course
    {
        return Course::query()->create(array_merge([
            'user_id' => $instructor->id,
            'title' => 'Flutter Bootcamp',
            'slug' => 'flutter-bootcamp-'.uniqid(),
            'subtitle' => 'Build real apps',
            'description' => 'A practical course.',
            'category' => Course::CATEGORY_DEVELOPMENT,
            'level' => Course::LEVEL_BEGINNER,
            'language' => 'en',
            'thumbnail_url' => 'https://example.com/cover.jpg',
            'price' => 0,
            'currency' => 'ATT',
            'outcomes' => ['Build an app'],
            'requirements' => ['A laptop'],
            'audience' => ['Beginners'],
            'lessons_count' => 2,
            'total_duration_seconds' => 600,
            'is_published' => true,
            'published_at' => now(),
        ], $attributes));
    }

    private function curriculum(Course $course): array
    {
        $section = CourseSection::query()->create([
            'course_id' => $course->id,
            'title' => 'Getting started',
            'position' => 0,
        ]);

        $preview = CourseLesson::query()->create([
            'course_id' => $course->id,
            'course_section_id' => $section->id,
            'title' => 'Welcome',
            'video_url' => 'https://example.com/welcome.mp4',
            'duration_seconds' => 300,
            'is_preview' => true,
            'position' => 0,
        ]);

        $locked = CourseLesson::query()->create([
            'course_id' => $course->id,
            'course_section_id' => $section->id,
            'title' => 'Deep dive',
            'video_url' => 'https://example.com/deep-dive.mp4',
            'duration_seconds' => 300,
            'is_preview' => false,
            'position' => 1,
        ]);

        $course->forceFill([
            'lessons_count' => 2,
            'total_duration_seconds' => 600,
        ])->save();

        return [$section, $preview, $locked];
    }

    private function fund(User $user, int $amount): Wallet
    {
        return Wallet::query()->create([
            'user_id' => $user->id,
            'type' => Wallet::TYPE_USER,
            'balance' => $amount,
            'currency' => 'ATT',
        ]);
    }

    public function test_catalog_lists_only_published_courses_and_filters(): void
    {
        $instructor = User::factory()->create();
        $viewer = User::factory()->create();

        $flutter = $this->course($instructor, ['title' => 'Flutter Bootcamp', 'category' => Course::CATEGORY_DEVELOPMENT, 'students_count' => 50]);
        $marketing = $this->course($instructor, [
            'title' => 'Marketing Basics',
            'category' => Course::CATEGORY_MARKETING,
            'level' => Course::LEVEL_ALL,
            'price' => 30000,
        ]);
        $this->course($instructor, ['title' => 'Hidden draft', 'is_published' => false, 'published_at' => null]);

        Sanctum::actingAs($viewer);

        $this->getJson('/api/v1/courses')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $flutter->id)
            ->assertJsonPath('data.0.is_enrolled', false);

        $this->getJson('/api/v1/courses?q=marketing')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $marketing->id);

        $this->getJson('/api/v1/courses?category=marketing&price=paid')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $marketing->id);

        $this->getJson('/api/v1/courses?price=free')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $flutter->id);
    }

    public function test_preview_lessons_are_visible_but_paid_lessons_stay_locked(): void
    {
        $instructor = User::factory()->create();
        $viewer = User::factory()->create();
        $course = $this->course($instructor);
        [, $preview, $locked] = $this->curriculum($course);

        Sanctum::actingAs($viewer);

        $this->getJson('/api/v1/courses/'.$course->id)
            ->assertOk()
            ->assertJsonPath('data.sections.0.lessons.0.id', $preview->id)
            ->assertJsonPath('data.sections.0.lessons.0.is_locked', false)
            ->assertJsonPath('data.sections.0.lessons.0.video_url', 'https://example.com/welcome.mp4')
            ->assertJsonPath('data.sections.0.lessons.1.id', $locked->id)
            ->assertJsonPath('data.sections.0.lessons.1.is_locked', true)
            ->assertJsonPath('data.sections.0.lessons.1.video_url', null);
    }

    public function test_free_course_enrolment_is_idempotent_and_unlocks_lessons(): void
    {
        $instructor = User::factory()->create();
        $student = User::factory()->create();
        $course = $this->course($instructor);
        $this->curriculum($course);

        Sanctum::actingAs($student);

        $this->postJson('/api/v1/courses/'.$course->id.'/enroll')
            ->assertCreated()
            ->assertJsonPath('data.course.id', $course->id)
            ->assertJsonPath('data.already_enrolled', false);

        $this->postJson('/api/v1/courses/'.$course->id.'/enroll')
            ->assertOk()
            ->assertJsonPath('data.already_enrolled', true);

        $this->assertSame(1, CourseEnrollment::query()->count());

        $this->getJson('/api/v1/courses/'.$course->id.'/learn')
            ->assertOk()
            ->assertJsonPath('data.course.is_enrolled', true)
            ->assertJsonPath('data.course.sections.0.lessons.1.is_locked', false)
            ->assertJsonPath('data.course.sections.0.lessons.1.video_url', 'https://example.com/deep-dive.mp4');

        $this->assertSame(1, $course->fresh()->students_count);
    }

    public function test_paid_enrolment_splits_payment_between_instructor_and_platform(): void
    {
        $instructor = User::factory()->create();
        $student = User::factory()->create();
        $course = $this->course($instructor, ['price' => 45000]);
        $this->fund($student, 100000);

        Sanctum::actingAs($student);

        $this->postJson('/api/v1/courses/'.$course->id.'/enroll')
            ->assertCreated()
            ->assertJsonPath('data.price_paid', 45000);

        $this->assertSame(55000, (int) $student->wallet()->first()->balance);
        $this->assertSame(31500, (int) $instructor->wallet()->first()->balance);
        $this->assertDatabaseHas('payments', [
            'user_id' => $student->id,
            'amount' => 45000,
            'gateway' => 'wallet',
        ]);

        $loyalty = LoyaltyAccount::query()->where('user_id', $student->id)->firstOrFail();
        $this->assertSame(45, (int) $loyalty->points_balance);
        $this->assertSame(45000, (int) $loyalty->lifetime_spend);
    }

    public function test_paid_enrolment_fails_without_enough_wallet_balance(): void
    {
        $instructor = User::factory()->create();
        $student = User::factory()->create();
        $course = $this->course($instructor, ['price' => 45000]);
        $this->fund($student, 1000);

        Sanctum::actingAs($student);

        $this->postJson('/api/v1/courses/'.$course->id.'/enroll')
            ->assertUnprocessable();

        $this->assertSame(0, CourseEnrollment::query()->count());
        $this->assertSame(1000, (int) $student->wallet()->first()->balance);
    }

    public function test_progress_updates_percentage_and_completion(): void
    {
        $instructor = User::factory()->create();
        $student = User::factory()->create();
        $course = $this->course($instructor);
        [, $preview, $locked] = $this->curriculum($course);

        Sanctum::actingAs($student);

        $this->postJson('/api/v1/courses/'.$course->id.'/enroll')->assertCreated();

        $this->postJson('/api/v1/courses/'.$course->id.'/progress', [
            'lesson_id' => $preview->id,
            'completed' => true,
            'watched_seconds' => 300,
        ])
            ->assertOk()
            ->assertJsonPath('data.progress_percent', 50)
            ->assertJsonPath('data.last_lesson_id', $preview->id);

        $this->postJson('/api/v1/courses/'.$course->id.'/progress', [
            'lesson_id' => $locked->id,
            'completed' => true,
        ])
            ->assertOk()
            ->assertJsonPath('data.progress_percent', 100);

        $this->assertNotNull(CourseEnrollment::query()->first()->completed_at);

        $this->getJson('/api/v1/learning/my-courses')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.progress_percent', 100);
    }

    public function test_progress_requires_enrolment(): void
    {
        $instructor = User::factory()->create();
        $student = User::factory()->create();
        $course = $this->course($instructor);
        [, $preview] = $this->curriculum($course);

        Sanctum::actingAs($student);

        $this->postJson('/api/v1/courses/'.$course->id.'/progress', [
            'lesson_id' => $preview->id,
            'completed' => true,
        ])->assertForbidden();

        $this->getJson('/api/v1/courses/'.$course->id.'/learn')->assertForbidden();
    }

    public function test_enrolled_students_can_review_and_rating_is_recomputed(): void
    {
        $instructor = User::factory()->create();
        $student = User::factory()->create();
        $course = $this->course($instructor);
        $this->curriculum($course);

        Sanctum::actingAs($student);

        $this->postJson('/api/v1/courses/'.$course->id.'/reviews', [
            'rating' => 5,
            'comment' => 'Excellent',
        ])->assertUnprocessable();

        $this->postJson('/api/v1/courses/'.$course->id.'/enroll')->assertCreated();

        $this->postJson('/api/v1/courses/'.$course->id.'/reviews', [
            'rating' => 5,
            'comment' => 'Excellent',
        ])
            ->assertCreated()
            ->assertJsonPath('data.rating', 5);

        $course->refresh();
        $this->assertSame(5.0, (float) $course->rating_avg);
        $this->assertSame(1, $course->reviews_count);

        $this->getJson('/api/v1/courses/'.$course->id.'/reviews')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.comment', 'Excellent');

        $this->deleteJson('/api/v1/courses/'.$course->id.'/reviews')->assertOk();

        $this->assertSame(0, CourseReview::query()->count());
        $this->assertSame(0, $course->fresh()->reviews_count);
    }

    public function test_instructor_can_build_and_publish_a_course(): void
    {
        $instructor = User::factory()->create();

        Sanctum::actingAs($instructor);

        $courseId = $this->postJson('/api/v1/instructor/courses', [
            'title' => 'Design Systems',
            'category' => Course::CATEGORY_DESIGN,
            'level' => Course::LEVEL_INTERMEDIATE,
            'price' => 30000,
        ])
            ->assertCreated()
            ->assertJsonPath('data.is_published', false)
            ->json('data.id');

        $this->postJson('/api/v1/instructor/courses/'.$courseId.'/publish')
            ->assertUnprocessable();

        $sectionId = $this->postJson('/api/v1/instructor/courses/'.$courseId.'/sections', [
            'title' => 'Foundations',
        ])
            ->assertCreated()
            ->json('data.id');

        $this->postJson('/api/v1/instructor/sections/'.$sectionId.'/lessons', [
            'title' => 'Colour and type',
            'video_url' => 'https://example.com/lesson.mp4',
            'duration_seconds' => 600,
            'is_preview' => true,
        ])->assertCreated();

        $this->assertSame(1, Course::query()->find($courseId)->lessons_count);

        $this->postJson('/api/v1/instructor/courses/'.$courseId.'/publish')
            ->assertOk()
            ->assertJsonPath('data.is_published', true);

        $this->getJson('/api/v1/instructor/overview')
            ->assertOk()
            ->assertJsonPath('data.courses_count', 1)
            ->assertJsonPath('data.published_count', 1);

        $this->getJson('/api/v1/courses')
            ->assertOk()
            ->assertJsonPath('data.0.id', $courseId);
    }

    public function test_other_users_cannot_edit_a_course_or_delete_one_with_students(): void
    {
        $instructor = User::factory()->create();
        $other = User::factory()->create();
        $student = User::factory()->create();
        $course = $this->course($instructor);
        $this->curriculum($course);

        Sanctum::actingAs($other);

        $this->patchJson('/api/v1/instructor/courses/'.$course->id, [
            'title' => 'Hijacked',
        ])->assertForbidden();

        Sanctum::actingAs($student);
        $this->postJson('/api/v1/courses/'.$course->id.'/enroll')->assertCreated();

        Sanctum::actingAs($instructor);
        $this->deleteJson('/api/v1/instructor/courses/'.$course->id)->assertStatus(409);

        $this->assertDatabaseHas('courses', ['id' => $course->id]);
    }

    public function test_unpublished_course_is_hidden_from_catalog_but_visible_to_its_owner(): void
    {
        $instructor = User::factory()->create();
        $viewer = User::factory()->create();
        $course = $this->course($instructor, ['is_published' => false, 'published_at' => null]);

        Sanctum::actingAs($viewer);
        $this->getJson('/api/v1/courses/'.$course->id)->assertNotFound();

        Sanctum::actingAs($instructor);
        $this->getJson('/api/v1/courses/'.$course->id)
            ->assertOk()
            ->assertJsonPath('data.id', $course->id)
            ->assertJsonPath('data.is_mine', true);
    }
}
