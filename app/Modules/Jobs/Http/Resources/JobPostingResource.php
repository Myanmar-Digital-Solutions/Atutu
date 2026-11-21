<?php

namespace App\Modules\Jobs\Http\Resources;

use App\Modules\Jobs\Models\JobPosting;
use App\Modules\Jobs\Support\JobCompanyMediaStorage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin JobPosting
 */
class JobPostingResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();

        return [
            'id' => $this->id,
            'title' => $this->title,
            'slug' => $this->slug,
            'company' => $this->company,
            'company_id' => $this->job_company_id,
            'company_page' => $this->when($this->relationLoaded('companyProfile'), fn () => $this->companyProfile === null ? null : [
                'id' => $this->companyProfile->id,
                'name' => $this->companyProfile->name,
                'slug' => $this->companyProfile->slug,
                'tagline' => $this->companyProfile->tagline,
                'logo_url' => app(JobCompanyMediaStorage::class)->url($this->companyProfile->logo_path),
                'verified' => $this->companyProfile->isVerified(),
            ]),
            'social_proof' => $this->when(isset($this->social_proof), fn (): array => (array) $this->social_proof),
            'employer_type' => $this->employerType(),
            'business' => $this->whenLoaded('business', fn () => $this->business === null ? null : [
                'id' => $this->business->id,
                'name' => $this->business->name,
                'slug' => $this->business->slug,
                'category' => $this->business->category,
                'logo_url' => $this->business->logo_url,
            ]),
            'category' => $this->category,
            'location' => $this->location,
            'employment_type' => $this->employment_type,
            'workplace_type' => $this->workplace(),
            'seniority_level' => $this->seniority_level,
            'easy_apply' => (bool) $this->easy_apply,
            'resume_required' => (bool) $this->resume_required,
            'accepts_profile_application' => $this->acceptsProfileApplications(),
            'screening_questions' => $this->when($this->relationLoaded('screeningQuestions'), fn () => $this->screeningQuestions
                ->map(fn ($question): array => [
                    'id' => $question->id,
                    'prompt' => $question->prompt,
                    'type' => $question->type,
                    'options' => array_values($question->options ?? []),
                    'required' => (bool) $question->required,
                ])
                ->values()
                ->all()),
            'description' => $this->description,
            'requirements' => $this->requirements,
            'skills' => array_values($this->skills ?? []),
            'salary_min' => $this->salary_min,
            'salary_max' => $this->salary_max,
            'currency' => $this->currency,
            'is_remote' => (bool) $this->is_remote,
            'contact_email' => $this->contact_email,
            'contact_phone' => $this->contact_phone,
            'apply_url' => $this->apply_url,
            'expires_at' => optional($this->expires_at)->toIso8601String(),
            'is_featured' => $this->isFeaturedNow(),
            'featured_until' => optional($this->featured_until)->toIso8601String(),
            'is_open' => $this->isOpen(),
            'is_mine' => $viewer !== null && $this->isOwnedBy($viewer),
            'can_manage' => $viewer !== null && $this->isOwnedBy($viewer),
            'is_saved' => (bool) ($this->is_saved ?? false),
            'views_count' => (int) ($this->views_count ?? 0),
            'saved_count' => (int) ($this->saved_count ?? 0),
            'shortlisted_count' => (int) ($this->shortlisted_count ?? 0),
            'fee_paid' => (int) $this->fee_paid,
            'applications_count' => (int) ($this->applications_count ?? 0),
            'employer' => $this->whenLoaded('employer', fn () => $this->employer === null ? null : [
                'id' => $this->employer->id,
                'name' => $this->employer->displayName(),
                'username' => $this->employer->username,
                'avatar_url' => $this->employer->avatar_url,
            ]),
            'has_applied' => (bool) ($this->has_applied ?? false),
            'my_application' => $this->whenLoaded('applications', fn () => $this->applications
                ->isEmpty()
                ? null
                : (new JobApplicationResource($this->applications->first()))->resolve($request)),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
