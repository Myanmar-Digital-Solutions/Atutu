<?php

namespace App\Modules\Learning\Services;

use App\Modules\Learning\Models\CourseCertificate;
use App\Modules\Learning\Models\CourseEnrollment;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Users\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CertificateService
{
    public function __construct(
        private readonly NotificationService $notifications,
    ) {}

    /**
     * Issue the completion certificate for an enrolment. Safe to call more
     * than once; an existing certificate is returned untouched.
     */
    public function issueFor(CourseEnrollment $enrollment): ?CourseCertificate
    {
        if (! $enrollment->isComplete()) {
            return null;
        }

        $existing = CourseCertificate::query()
            ->where('course_enrollment_id', $enrollment->id)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        return DB::transaction(function () use ($enrollment): ?CourseCertificate {
            /** @var CourseEnrollment|null $locked */
            $locked = CourseEnrollment::query()
                ->whereKey($enrollment->id)
                ->lockForUpdate()
                ->first();

            if ($locked === null || ! $locked->isComplete()) {
                return null;
            }

            $existing = CourseCertificate::query()
                ->where('course_enrollment_id', $locked->id)
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            $course = $locked->course()->with('business')->first();
            $learner = $locked->user()->first();

            if ($course === null || $learner === null) {
                return null;
            }

            $business = $course->business;
            $instructor = $course->instructor;
            $issuerType = $business !== null
                ? CourseCertificate::ISSUER_BUSINESS
                : CourseCertificate::ISSUER_USER;
            $issuerName = $business?->name
                ?? $instructor?->displayName()
                ?? 'Atutu Learning';

            try {
                $certificate = CourseCertificate::query()->create([
                    'course_enrollment_id' => $locked->id,
                    'course_id' => $course->id,
                    'user_id' => $learner->id,
                    'issuer_user_id' => $course->user_id,
                    'business_id' => $business?->id,
                    'certificate_number' => $this->uniqueNumber((int) $course->id),
                    'verification_code' => $this->uniqueVerificationCode(),
                    'recipient_name' => $learner->displayName(),
                    'course_title' => $course->title,
                    'issuer_name' => $issuerName,
                    'issuer_type' => $issuerType,
                    'category' => $course->category,
                    'issued_at' => now(),
                    'metadata' => [
                        'course_slug' => $course->slug,
                        'progress_percent' => (int) $locked->progress_percent,
                    ],
                ]);
            } catch (UniqueConstraintViolationException) {
                return CourseCertificate::query()
                    ->where('course_enrollment_id', $locked->id)
                    ->first();
            }

            $this->notifications->notify(
                $learner,
                'course.certificate_issued',
                'Certificate earned',
                'You earned a certificate for '.$course->title.' issued by '.$issuerName.'.',
                [
                    'course_id' => $course->id,
                    'certificate_id' => $certificate->id,
                    'certificate_number' => $certificate->certificate_number,
                ],
            );

            return $certificate;
        });
    }

    public function revoke(
        CourseCertificate $certificate,
        User $actor,
        ?string $reason = null,
    ): CourseCertificate {
        if (! $certificate->canBeManagedBy($actor)) {
            abort(403);
        }

        if ($certificate->isRevoked()) {
            return $certificate;
        }

        $certificate->forceFill([
            'revoked_at' => now(),
            'revoked_by' => $actor->id,
            'revocation_reason' => $reason !== null && trim($reason) !== ''
                ? mb_substr(trim($reason), 0, 300)
                : null,
        ])->save();

        $this->notifications->notify(
            $certificate->user_id,
            'course.certificate_revoked',
            'Certificate revoked',
            'Your certificate for '.$certificate->course_title.' was revoked.',
            [
                'course_id' => $certificate->course_id,
                'certificate_id' => $certificate->id,
                'certificate_number' => $certificate->certificate_number,
            ],
        );

        return $certificate->refresh();
    }

    private function uniqueNumber(int $courseId): string
    {
        do {
            $number = sprintf(
                'ATU-LRN-%s-%05d-%s',
                now()->format('ym'),
                $courseId,
                Str::upper(Str::random(5)),
            );
        } while (CourseCertificate::query()->where('certificate_number', $number)->exists());

        return $number;
    }

    private function uniqueVerificationCode(): string
    {
        do {
            $code = implode('-', [
                Str::upper(Str::random(4)),
                Str::upper(Str::random(4)),
                Str::upper(Str::random(4)),
            ]);
        } while (CourseCertificate::query()->where('verification_code', $code)->exists());

        return $code;
    }
}
