<?php

namespace App\Modules\Jobs\Http\Resources;

use App\Modules\Jobs\Models\JobCandidateEducation;
use App\Modules\Jobs\Models\JobCandidateExperience;
use App\Modules\Jobs\Models\JobCandidateProfile;
use App\Modules\Jobs\Support\JobResumeStorage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin JobCandidateProfile
 */
class JobCandidateProfileResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        $isSelf = $viewer !== null && $viewer->id === $this->user_id;

        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'headline' => $this->headline,
            'location' => $this->location,
            'about' => $this->about,
            'skills' => array_values($this->skills ?? []),
            'links' => array_values($this->links ?? []),
            'open_to_work' => (bool) $this->open_to_work,
            'is_discoverable' => (bool) $this->is_discoverable,
            'open_to' => [
                'categories' => array_values($this->open_to_categories ?? []),
                'types' => array_values($this->open_to_types ?? []),
                'workplaces' => array_values($this->open_to_workplaces ?? []),
                'salary_min' => $this->salary_expectation_min,
                'salary_max' => $this->salary_expectation_max,
                'currency' => $this->currency,
            ],
            'resume' => $this->when($isSelf, fn () => $this->hasResume() ? [
                'name' => $this->resume_name,
                'uploaded_at' => optional($this->resume_uploaded_at)->toIso8601String(),
                'url' => app(JobResumeStorage::class)->url($this->resume_path),
            ] : null),
            'user' => $this->whenLoaded('user', fn () => $this->user === null ? null : [
                'id' => $this->user->id,
                'name' => $this->user->displayName(),
                'username' => $this->user->username,
                'avatar_url' => $this->user->avatar_url,
            ]),
            'experiences' => $this->whenLoaded('experiences', fn () => $this->experiences
                ->map(fn (JobCandidateExperience $item): array => [
                    'id' => $item->id,
                    'title' => $item->title,
                    'company' => $item->company,
                    'company_id' => $item->job_company_id,
                    'company_page' => $item->relationLoaded('companyProfile') && $item->companyProfile !== null
                        ? [
                            'id' => $item->companyProfile->id,
                            'name' => $item->companyProfile->name,
                            'slug' => $item->companyProfile->slug,
                        ]
                        : null,
                    'location' => $item->location,
                    'starts_at' => optional($item->starts_at)->format('Y-m-d'),
                    'ends_at' => optional($item->ends_at)->format('Y-m-d'),
                    'is_current' => (bool) $item->is_current,
                    'description' => $item->description,
                ])
                ->values()
                ->all()),
            'educations' => $this->whenLoaded('educations', fn () => $this->educations
                ->map(fn (JobCandidateEducation $item): array => [
                    'id' => $item->id,
                    'school' => $item->school,
                    'degree' => $item->degree,
                    'field' => $item->field,
                    'start_year' => $item->start_year,
                    'end_year' => $item->end_year,
                    'description' => $item->description,
                ])
                ->values()
                ->all()),
            'updated_at' => optional($this->updated_at)->toIso8601String(),
        ];
    }
}
