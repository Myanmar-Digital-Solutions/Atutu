<?php

namespace Tests\Feature;

use App\Modules\Jobs\Models\JobApplication;
use App\Modules\Jobs\Models\JobPosting;
use App\Modules\Learning\Models\Course;
use App\Modules\Learning\Models\CourseCertificate;
use App\Modules\Learning\Models\CourseEnrollment;
use App\Modules\Learning\Models\CourseLesson;
use App\Modules\Learning\Models\CourseSection;
use App\Modules\MiniApps\Models\Business;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LearningCertificateTest extends TestCase
{
    use RefreshDatabase;

    private function course(User $instructor, array $attributes = []): Course
    {
        return Course::query()->create(array_merge([
            'user_id' => $instructor->id,
            'title' => 'Flutter Bootcamp',
            'slug' => 'flutter-bootcamp-'.uniqid(),
            'category' => Course::CATEGORY_DEVELOPMENT,
            'level' => Course::LEVEL_BEGINNER,
            'language' => 'en',
            'price' => 0,
            'currency' => 'ATT',
            'lessons_count' => 1,
            'total_duration_seconds' => 600,
            'is_published' => true,
            'published_at' => now(),
        ], $attributes));
    }

    private function curriculum(Course $course): CourseLesson
    {
        $section = CourseSection::query()->create([
            'course_id' => $course->id,
            'title' => 'Getting started',
            'position' => 0,
        ]);

        return CourseLesson::query()->create([
            'course_id' => $course->id,
            'course_section_id' => $section->id,
            'title' => 'Welcome',
            'video_url' => 'https://example.com/welcome.mp4',
            'duration_seconds' => 600,
            'is_preview' => true,
            'position' => 0,
        ]);
    }

    private function complete(User $student, Course $course, CourseLesson $lesson): void
    {
        Sanctum::actingAs($student);

        $this->postJson('/api/v1/courses/'.$course->id.'/enroll')->assertCreated();

        $this->postJson('/api/v1/courses/'.$course->id.'/progress', [
            'lesson_id' => $lesson->id,
            'completed' => true,
            'watched_seconds' => 600,
        ])
            ->assertOk()
            ->assertJsonPath('data.progress_percent', 100)
            ->assertJsonPath('data.certificate.course_title', $course->title);
    }

    private function job(User $employer, array $attributes = []): JobPosting
    {
        return JobPosting::query()->create(array_merge([
            'user_id' => $employer->id,
            'title' => 'Flutter Developer',
            'slug' => 'flutter-developer-'.uniqid(),
            'company' => 'Yangon Tech Works',
            'category' => JobPosting::CATEGORY_TECHNOLOGY,
            'employment_type' => JobPosting::TYPE_FULL_TIME,
            'currency' => 'ATT',
            'skills' => ['flutter'],
            'is_active' => true,
        ], $attributes));
    }

    public function test_completing_a_course_issues_a_certificate_from_the_instructor(): void
    {
        $instructor = User::factory()->create();
        $student = User::factory()->create();
        $course = $this->course($instructor);
        $lesson = $this->curriculum($course);

        $this->complete($student, $course, $lesson);

        $this->assertDatabaseHas('course_certificates', [
            'course_id' => $course->id,
            'user_id' => $student->id,
            'issuer_user_id' => $instructor->id,
            'issuer_type' => CourseCertificate::ISSUER_USER,
            'course_title' => $course->title,
        ]);

        $certificate = CourseCertificate::query()->firstOrFail();
        $this->assertSame($student->displayName(), $certificate->recipient_name);
        $this->assertNotNull($certificate->certificate_number);
        $this->assertNotNull($certificate->verification_code);

        Sanctum::actingAs($student);

        $this->getJson('/api/v1/learning/my-courses')
            ->assertOk()
            ->assertJsonPath('data.0.certificate.id', $certificate->id)
            ->assertJsonPath('data.0.certificate.issuer_name', $instructor->displayName());

        $this->getJson('/api/v1/learning/certificates')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $certificate->id);

        $this->getJson('/api/v1/courses/'.$course->id.'/certificate')
            ->assertOk()
            ->assertJsonPath('data.certificate_number', $certificate->certificate_number);

        $this->getJson('/api/v1/courses/'.$course->id)
            ->assertOk()
            ->assertJsonPath('data.certificate.id', $certificate->id);
    }

    public function test_business_courses_issue_certificates_in_the_business_name(): void
    {
        $instructor = User::factory()->create();
        $student = User::factory()->create();

        $business = Business::query()->create([
            'name' => 'Atutu Academy',
            'slug' => 'atutu-academy-'.uniqid(),
            'category' => Business::CATEGORY_SERVICE,
            'is_active' => true,
        ]);

        $vendor = Vendor::query()->create([
            'user_id' => $instructor->id,
            'name' => 'Atutu Academy',
            'slug' => 'atutu-academy-vendor-'.uniqid(),
            'status' => Vendor::STATUS_ACTIVE,
        ]);

        $business->vendors()->attach($vendor->id);

        $course = $this->course($instructor, ['business_id' => $business->id]);
        $lesson = $this->curriculum($course);

        $this->complete($student, $course, $lesson);

        $this->assertDatabaseHas('course_certificates', [
            'course_id' => $course->id,
            'business_id' => $business->id,
            'issuer_type' => CourseCertificate::ISSUER_BUSINESS,
            'issuer_name' => $business->name,
        ]);
    }

    public function test_certificate_is_issued_once_and_only_the_issuer_can_revoke_it(): void
    {
        $instructor = User::factory()->create();
        $student = User::factory()->create();
        $other = User::factory()->create();
        $course = $this->course($instructor);
        $lesson = $this->curriculum($course);

        $this->complete($student, $course, $lesson);

        $certificate = CourseCertificate::query()->firstOrFail();

        // Completing the same lesson again must not create a duplicate.
        $this->postJson('/api/v1/courses/'.$course->id.'/progress', [
            'lesson_id' => $lesson->id,
            'completed' => true,
        ])->assertOk();

        $this->assertSame(1, CourseCertificate::query()->count());

        Sanctum::actingAs($other);
        $this->postJson('/api/v1/certificates/'.$certificate->id.'/revoke', [
            'reason' => 'Not allowed',
        ])->assertForbidden();

        Sanctum::actingAs($instructor);
        $this->postJson('/api/v1/certificates/'.$certificate->id.'/revoke', [
            'reason' => 'Issued in error',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', CourseCertificate::STATUS_REVOKED)
            ->assertJsonPath('data.revocation_reason', 'Issued in error');

        $this->assertNotNull($certificate->fresh()->revoked_at);

        Sanctum::actingAs($student);
        $this->getJson('/api/v1/learning/certificates')
            ->assertOk()
            ->assertJsonPath('data.0.status', CourseCertificate::STATUS_REVOKED);
    }

    public function test_job_application_exposes_selected_learning_certificates_to_the_employer(): void
    {
        $instructor = User::factory()->create();
        $student = User::factory()->create();
        $employer = User::factory()->create();
        $course = $this->course($instructor, ['title' => 'Flutter Bootcamp']);
        $lesson = $this->curriculum($course);

        $this->complete($student, $course, $lesson);
        $certificate = CourseCertificate::query()->firstOrFail();
        $job = $this->job($employer);

        Sanctum::actingAs($student);

        $applicationId = $this->postJson('/api/v1/jobs/'.$job->id.'/apply', [
            'cover_letter' => 'I just finished the Flutter bootcamp.',
            'certificate_ids' => [$certificate->id],
        ])
            ->assertCreated()
            ->assertJsonPath('data.certificates.0.id', $certificate->id)
            ->assertJsonPath('data.certificates.0.is_relevant', true)
            ->json('data.id');

        $this->assertDatabaseHas('job_application_certificates', [
            'job_application_id' => $applicationId,
            'course_certificate_id' => $certificate->id,
        ]);

        Sanctum::actingAs($employer);

        $this->getJson('/api/v1/jobs/applications/'.$applicationId)
            ->assertOk()
            ->assertJsonPath('data.applicant.id', $student->id)
            ->assertJsonPath('data.certificates.0.course_title', 'Flutter Bootcamp')
            ->assertJsonPath('data.certificates.0.issuer_name', $instructor->displayName())
            ->assertJsonPath('data.certificates.0.is_relevant', true);

        Sanctum::actingAs($student);

        $this->getJson('/api/v1/jobs/applications/mine')
            ->assertOk()
            ->assertJsonPath('data.0.certificates.0.id', $certificate->id);
    }

    public function test_all_valid_certificates_are_attached_when_no_selection_is_sent(): void
    {
        $instructor = User::factory()->create();
        $student = User::factory()->create();
        $employer = User::factory()->create();
        $course = $this->course($instructor);
        $lesson = $this->curriculum($course);

        $this->complete($student, $course, $lesson);
        $certificate = CourseCertificate::query()->firstOrFail();
        $job = $this->job($employer);

        Sanctum::actingAs($student);

        $this->postJson('/api/v1/jobs/'.$job->id.'/apply', [
            'cover_letter' => 'Please see my certificate.',
        ])
            ->assertCreated()
            ->assertJsonPath('data.certificates.0.id', $certificate->id);

        $this->assertSame(
            1,
            JobApplication::query()->firstOrFail()->certificates()->count(),
        );
    }

    public function test_employer_can_open_a_certificate_attached_to_their_application(): void
    {
        $instructor = User::factory()->create();
        $student = User::factory()->create();
        $employer = User::factory()->create();
        $stranger = User::factory()->create();
        $course = $this->course($instructor);
        $lesson = $this->curriculum($course);

        $this->complete($student, $course, $lesson);
        $certificate = CourseCertificate::query()->firstOrFail();
        $job = $this->job($employer);

        Sanctum::actingAs($student);
        $this->postJson('/api/v1/jobs/'.$job->id.'/apply', [
            'certificate_ids' => [$certificate->id],
        ])->assertCreated();

        Sanctum::actingAs($employer);
        $this->getJson('/api/v1/certificates/'.$certificate->id)
            ->assertOk()
            ->assertJsonPath('data.id', $certificate->id)
            ->assertJsonPath('data.certificate_number', $certificate->certificate_number);

        Sanctum::actingAs($stranger);
        $this->getJson('/api/v1/certificates/'.$certificate->id)->assertForbidden();
    }

    public function test_cannot_attach_another_users_certificate(): void
    {
        $instructor = User::factory()->create();
        $student = User::factory()->create();
        $stranger = User::factory()->create();
        $employer = User::factory()->create();
        $course = $this->course($instructor);
        $lesson = $this->curriculum($course);

        $this->complete($student, $course, $lesson);
        $certificate = CourseCertificate::query()->firstOrFail();
        $job = $this->job($employer);

        Sanctum::actingAs($stranger);

        $this->postJson('/api/v1/jobs/'.$job->id.'/apply', [
            'certificate_ids' => [$certificate->id],
        ])->assertUnprocessable();

        $this->assertSame(0, JobApplication::query()->count());
        $this->assertSame(0, CourseEnrollment::query()->where('user_id', $stranger->id)->count());
    }
}
