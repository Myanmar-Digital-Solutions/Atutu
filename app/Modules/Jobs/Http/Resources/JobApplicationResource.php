<?php

namespace App\Modules\Jobs\Http\Resources;

use App\Modules\Jobs\Models\JobApplication;
use App\Modules\Jobs\Models\JobApplicationAnswer;
use App\Modules\Jobs\Support\JobResumeStorage;
use App\Modules\Learning\Models\CourseCertificate;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin JobApplication
 */
class JobApplicationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        $job = $this->relationLoaded('job') ? $this->job : null;
        $isEmployer = $job !== null && $viewer !== null && $job->isOwnedBy($viewer);
        $isApplicant = $viewer !== null && $this->user_id === $viewer->id;

        return [
            'id' => $this->id,
            'status' => $this->status,
            'cover_letter' => $this->cover_letter,
            'applied_via' => $this->applied_via ?? JobApplication::VIA_MANUAL,
            'resume' => $this->when(
                $this->hasResume() && ($isEmployer || $isApplicant),
                fn () => $this->resume_path === null ? null : [
                    'name' => $this->resume_name ?: 'Resume',
                    'url' => app(JobResumeStorage::class)->url($this->resume_path),
                ],
            ),
            'answers' => $this->whenLoaded('answers', fn () => $this->answers
                ->map(fn (JobApplicationAnswer $answer): array => [
                    'id' => (int) $answer->id,
                    'question_id' => $answer->job_screening_question_id,
                    'prompt' => (string) $answer->prompt,
                    'type' => (string) $answer->type,
                    'answer' => $answer->answer,
                ])
                ->values()
                ->all()),
            'tags' => $this->when($isEmployer, fn () => array_values($this->tags ?? [])),
            'rating' => $this->when($isEmployer, fn () => $this->rating === null ? null : (int) $this->rating),
            'profile_snapshot' => $this->when(
                $isEmployer || $isApplicant,
                fn () => is_array($this->profile_snapshot) ? $this->profile_snapshot : null,
            ),
            'team_id' => $this->team_id,
            'team' => $this->whenLoaded('team', fn () => $this->team === null ? null : [
                'id' => $this->team->id,
                'name' => $this->team->name,
                'slug' => $this->team->slug,
                'profession' => $this->team->profession,
                'avatar_url' => $this->team->avatar_url,
            ]),
            'team_engagement' => $this->whenLoaded('teamEngagement', fn () => $this->teamEngagement === null ? null : [
                'id' => $this->teamEngagement->id,
                'status' => $this->teamEngagement->status,
            ]),
            'employer_notes' => $this->when($isEmployer, fn () => $this->employer_notes),
            'is_new' => $this->when($isEmployer, fn () => $this->employer_viewed_at === null),
            'employer_viewed_at' => $this->when(
                $isEmployer,
                fn () => optional($this->employer_viewed_at)->toIso8601String(),
            ),
            'interview_at' => optional($this->interview_at)->toIso8601String(),
            'interview_mode' => $this->interview_mode,
            'interview_location' => $this->interview_location,
            'interview_notes' => $this->interview_notes,
            'status_changed_at' => optional($this->status_changed_at)->toIso8601String(),
            'withdrawn_at' => optional($this->withdrawn_at)->toIso8601String(),
            'can_withdraw' => $isApplicant && $this->isWithdrawable(),
            'job' => $this->whenLoaded('job', fn () => $this->job === null ? null : [
                'id' => $this->job->id,
                'title' => $this->job->title,
                'slug' => $this->job->slug,
                'company' => $this->job->company,
                'employer_type' => $this->job->employerType(),
                'business' => $this->job->relationLoaded('business') && $this->job->business !== null
                    ? [
                        'id' => $this->job->business->id,
                        'name' => $this->job->business->name,
                        'slug' => $this->job->business->slug,
                        'category' => $this->job->business->category,
                        'logo_url' => $this->job->business->logo_url,
                    ]
                    : null,
                'category' => $this->job->category,
                'location' => $this->job->location,
                'employment_type' => $this->job->employment_type,
                'workplace_type' => $this->job->workplace(),
                'seniority_level' => $this->job->seniority_level,
                'easy_apply' => (bool) $this->job->easy_apply,
                'company_id' => $this->job->job_company_id,
                'salary_min' => $this->job->salary_min,
                'salary_max' => $this->job->salary_max,
                'currency' => $this->job->currency,
                'is_remote' => (bool) $this->job->is_remote,
                'is_open' => $this->job->isOpen(),
            ]),
            'applicant' => $this->whenLoaded('user', fn () => $this->user === null ? null : [
                'id' => $this->user->id,
                'name' => $this->user->displayName(),
                'username' => $this->user->username,
                'avatar_url' => $this->user->avatar_url,
            ]),
            'certificates' => $this->whenLoaded('certificates', fn () => $this->certificates
                ->map(fn (CourseCertificate $certificate) => [
                    'id' => $certificate->id,
                    'certificate_number' => $certificate->certificate_number,
                    'verification_code' => $certificate->verification_code,
                    'course_title' => $certificate->course_title,
                    'category' => $certificate->category,
                    'issuer_name' => $certificate->issuer_name,
                    'issuer_type' => $certificate->issuer_type,
                    'status' => $certificate->status(),
                    'is_valid' => $certificate->isValid(),
                    'issued_at' => optional($certificate->issued_at)->toIso8601String(),
                    'is_relevant' => $job !== null && $certificate->isRelevantTo($job),
                    'course' => $certificate->course === null ? null : [
                        'id' => $certificate->course->id,
                        'slug' => $certificate->course->slug,
                        'thumbnail_url' => $certificate->course->thumbnail_url,
                    ],
                    'business' => $certificate->business === null ? null : [
                        'id' => $certificate->business->id,
                        'name' => $certificate->business->name,
                        'logo_url' => $certificate->business->logo_url,
                    ],
                ])
                ->values()
                ->all()),
            'timeline' => $this->whenLoaded('events', fn () => $this->events
                ->map(fn ($event) => [
                    'id' => $event->id,
                    'type' => $event->type,
                    'from_status' => $event->from_status,
                    'to_status' => $event->to_status,
                    'message' => $event->message,
                    'actor' => $event->relationLoaded('actor') && $event->actor !== null
                        ? ['id' => $event->actor->id, 'name' => $event->actor->displayName()]
                        : null,
                    'created_at' => optional($event->created_at)->toIso8601String(),
                ])
                ->values()
                ->all()),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
