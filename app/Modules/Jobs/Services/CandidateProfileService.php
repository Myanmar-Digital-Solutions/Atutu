<?php

namespace App\Modules\Jobs\Services;

use App\Modules\Jobs\Models\JobCandidateEducation;
use App\Modules\Jobs\Models\JobCandidateExperience;
use App\Modules\Jobs\Models\JobCandidateProfile;
use App\Modules\Jobs\Models\JobCompany;
use App\Modules\Jobs\Models\JobPosting;
use App\Modules\Jobs\Support\JobResumeStorage;
use App\Modules\Jobs\Support\JobText;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CandidateProfileService
{
    public function __construct(
        private readonly JobResumeStorage $resumes,
    ) {}

    public function forUser(User $user): JobCandidateProfile
    {
        return JobCandidateProfile::query()->firstOrNew(['user_id' => $user->id]);
    }

    public function exists(User $user): bool
    {
        return JobCandidateProfile::query()->where('user_id', $user->id)->exists();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(JobCandidateProfile $profile, array $attributes): JobCandidateProfile
    {
        $updates = [];

        foreach (['headline', 'location', 'about'] as $field) {
            if (array_key_exists($field, $attributes)) {
                $updates[$field] = JobText::nullify($attributes[$field]);
            }
        }

        if (array_key_exists('skills', $attributes)) {
            $updates['skills'] = JobText::list((array) ($attributes['skills'] ?? []), 20, 40);
        }

        if (array_key_exists('links', $attributes)) {
            $updates['links'] = $this->normalizeLinks((array) ($attributes['links'] ?? []));
        }

        if (array_key_exists('open_to_work', $attributes)) {
            $updates['open_to_work'] = filter_var($attributes['open_to_work'], FILTER_VALIDATE_BOOLEAN);
        }

        if (array_key_exists('is_discoverable', $attributes)) {
            $updates['is_discoverable'] = filter_var($attributes['is_discoverable'], FILTER_VALIDATE_BOOLEAN);
        }

        $updates = array_merge(
            $updates,
            $this->normalizeChoices($attributes, 'open_to_categories', JobPosting::CATEGORIES),
            $this->normalizeChoices($attributes, 'open_to_types', JobPosting::EMPLOYMENT_TYPES),
            $this->normalizeChoices($attributes, 'open_to_workplaces', JobPosting::WORKPLACE_TYPES),
        );

        foreach (['salary_expectation_min', 'salary_expectation_max'] as $field) {
            if (! array_key_exists($field, $attributes)) {
                continue;
            }

            $value = $attributes[$field];
            $updates[$field] = ($value === null || $value === '') ? null : max(0, (int) $value);
        }

        $min = $updates['salary_expectation_min'] ?? $profile->salary_expectation_min;
        $max = $updates['salary_expectation_max'] ?? $profile->salary_expectation_max;

        if ($min !== null && $max !== null && $min > $max) {
            throw ValidationException::withMessages([
                'salary_expectation_min' => ['The minimum expectation must be below the maximum.'],
            ]);
        }

        if ($updates === []) {
            return $profile;
        }

        $profile->forceFill($updates)->save();

        return $profile->refresh();
    }

    public function storeResume(JobCandidateProfile $profile, UploadedFile $file): JobCandidateProfile
    {
        $previous = $profile->resume_path;
        $extension = strtolower($file->getClientOriginalExtension() ?: (string) $file->extension());

        if (! in_array($extension, $this->resumeExtensions(), true)) {
            throw ValidationException::withMessages([
                'resume' => ['Attach a PDF, DOC or DOCX resume.'],
            ]);
        }

        if ($file->getSize() > $this->resumes->maxKb() * 1024) {
            throw ValidationException::withMessages([
                'resume' => ['The resume must be smaller than '.round($this->resumes->maxKb() / 1024, 1).' MB.'],
            ]);
        }

        $profile->forceFill([
            'resume_path' => $this->resumes->store($file, (int) $profile->user_id),
            'resume_name' => Str::limit(trim((string) $file->getClientOriginalName()) ?: 'resume.'.$extension, 160, ''),
            'resume_uploaded_at' => now(),
        ])->save();

        if ($previous !== null) {
            $this->resumes->delete($previous);
        }

        return $profile->refresh();
    }

    public function clearResume(JobCandidateProfile $profile): void
    {
        if ($profile->resume_path !== null) {
            $this->resumes->delete($profile->resume_path);
        }

        $profile->forceFill([
            'resume_path' => null,
            'resume_name' => null,
            'resume_uploaded_at' => null,
        ])->save();
    }

    public function resumes(): JobResumeStorage
    {
        return $this->resumes;
    }

    /**
     * @return list<string>
     */
    public function resumeExtensions(): array
    {
        return ['pdf', 'doc', 'docx'];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function addExperience(JobCandidateProfile $profile, array $attributes): JobCandidateExperience
    {
        $experience = new JobCandidateExperience($this->experienceAttributes($attributes));
        $experience->job_candidate_profile_id = $profile->id;
        $experience->save();

        return $experience;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function updateExperience(JobCandidateExperience $experience, array $attributes): JobCandidateExperience
    {
        $experience->forceFill($this->experienceAttributes($attributes))->save();

        return $experience->refresh();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function addEducation(JobCandidateProfile $profile, array $attributes): JobCandidateEducation
    {
        $education = new JobCandidateEducation($this->educationAttributes($attributes));
        $education->job_candidate_profile_id = $profile->id;
        $education->save();

        return $education;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function updateEducation(JobCandidateEducation $education, array $attributes): JobCandidateEducation
    {
        $education->forceFill($this->educationAttributes($attributes))->save();

        return $education->refresh();
    }

    /**
     * The profile as it travels with an application. Employers keep reading the
     * same details even after the candidate edits their profile.
     *
     * @return array<string, mixed>
     */
    public function snapshot(JobCandidateProfile $profile, bool $loaded = true): array
    {
        if ($loaded && ! $profile->relationLoaded('experiences')) {
            $profile->load(['experiences.companyProfile', 'educations']);
        }

        return [
            'headline' => $profile->headline,
            'location' => $profile->location,
            'about' => $profile->about,
            'skills' => array_values($profile->skills ?? []),
            'links' => array_values($profile->links ?? []),
            'open_to_work' => (bool) $profile->open_to_work,
            'salary_expectation_min' => $profile->salary_expectation_min,
            'salary_expectation_max' => $profile->salary_expectation_max,
            'currency' => $profile->currency,
            'experience' => $profile->experiences
                ->map(fn (JobCandidateExperience $item): array => [
                    'title' => $item->title,
                    'company' => $item->company,
                    'location' => $item->location,
                    'starts_at' => optional($item->starts_at)->format('Y-m-d'),
                    'ends_at' => optional($item->ends_at)->format('Y-m-d'),
                    'is_current' => (bool) $item->is_current,
                    'description' => $item->description,
                ])
                ->values()
                ->all(),
            'education' => $profile->educations
                ->map(fn (JobCandidateEducation $item): array => [
                    'school' => $item->school,
                    'degree' => $item->degree,
                    'field' => $item->field,
                    'start_year' => $item->start_year,
                    'end_year' => $item->end_year,
                ])
                ->values()
                ->all(),
            'captured_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Recruiter-side search over members who are open to work.
     *
     * @param  array<string, mixed>  $filters
     */
    public function talentQuery(array $filters): Builder
    {
        $query = JobCandidateProfile::query()
            ->discoverable()
            ->with(['user', 'experiences.companyProfile', 'educations'])
            ->latest('updated_at');

        if (isset($filters['q']) && trim((string) $filters['q']) !== '') {
            $term = '%'.addcslashes(trim((string) $filters['q']), '%_\\').'%';

            $query->where(function (Builder $inner) use ($term): void {
                $inner->where('headline', 'like', $term)
                    ->orWhere('about', 'like', $term)
                    ->orWhere('location', 'like', $term)
                    ->orWhere('skills', 'like', $term)
                    ->orWhereHas('experiences', fn (Builder $experience) => $experience
                        ->where('title', 'like', $term)
                        ->orWhere('company', 'like', $term));
            });
        }

        if (isset($filters['skill']) && trim((string) $filters['skill']) !== '') {
            $query->whereJsonContains('skills', Str::lower(trim((string) $filters['skill'])));
        }

        if (isset($filters['location']) && trim((string) $filters['location']) !== '') {
            $query->where('location', 'like', '%'.addcslashes(trim((string) $filters['location']), '%_\\').'%');
        }

        if (isset($filters['category'])) {
            $query->whereJsonContains('open_to_categories', (string) $filters['category']);
        }

        if (isset($filters['type'])) {
            $query->whereJsonContains('open_to_types', (string) $filters['type']);
        }

        if (isset($filters['workplace'])) {
            $query->whereJsonContains('open_to_workplaces', (string) $filters['workplace']);
        }

        if (array_key_exists('has_resume', $filters)) {
            filter_var($filters['has_resume'], FILTER_VALIDATE_BOOLEAN)
                ? $query->whereNotNull('resume_path')
                : $query->whereNull('resume_path');
        }

        return $query;
    }

    public function visibleTo(JobCandidateProfile $profile, User $viewer): bool
    {
        return $profile->user_id === $viewer->id
            || ((bool) $profile->is_discoverable && (bool) $profile->open_to_work);
    }

    /**
     * Experiences are month-precise, like a LinkedIn timeline entry.
     */
    private function month(string $value, string $field): string
    {
        try {
            return Carbon::parse($value)->startOfMonth()->toDateString();
        } catch (\Throwable) {
            throw ValidationException::withMessages([
                $field => ['Use a valid month, for example 2024-03-01.'],
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function experienceAttributes(array $attributes): array
    {
        $startsAt = $attributes['starts_at'] ?? null;
        $endsAt = $attributes['ends_at'] ?? null;
        $isCurrent = filter_var($attributes['is_current'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if ($startsAt === null || (! $isCurrent && ($endsAt === null || $endsAt === ''))) {
            throw ValidationException::withMessages([
                'starts_at' => ['A start date is required, and an end date unless the role is current.'],
            ]);
        }

        $title = JobText::nullify($attributes['title'] ?? null);

        if ($title === null) {
            throw ValidationException::withMessages([
                'title' => ['Tell us the role title.'],
            ]);
        }

        $start = $this->month((string) $startsAt, 'starts_at');
        $end = $isCurrent || $endsAt === null || $endsAt === ''
            ? null
            : $this->month((string) $endsAt, 'ends_at');

        if ($end !== null && $end < $start) {
            throw ValidationException::withMessages([
                'ends_at' => ['The end date must come after the start date.'],
            ]);
        }

        $company = JobText::nullify($attributes['company'] ?? null);

        if ($company === null) {
            throw ValidationException::withMessages([
                'company' => ['Tell us where you worked.'],
            ]);
        }

        return [
            'title' => Str::limit($title, 140, ''),
            'company' => Str::limit($company, 160, ''),
            'job_company_id' => $this->matchCompany($company)?->id,
            'location' => JobText::nullify($attributes['location'] ?? null),
            'starts_at' => $start,
            'ends_at' => $end,
            'is_current' => $isCurrent,
            'description' => JobText::nullify($attributes['description'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function educationAttributes(array $attributes): array
    {
        $school = JobText::nullify($attributes['school'] ?? null);

        if ($school === null) {
            throw ValidationException::withMessages([
                'school' => ['Tell us where you studied.'],
            ]);
        }

        $startYear = isset($attributes['start_year']) ? (int) $attributes['start_year'] : null;
        $endYear = isset($attributes['end_year']) ? (int) $attributes['end_year'] : null;
        $thisYear = (int) now()->format('Y');

        foreach (['start_year' => $startYear, 'end_year' => $endYear] as $field => $year) {
            if ($year !== null && ($year < 1950 || $year > $thisYear + 10)) {
                throw ValidationException::withMessages([
                    $field => ['Enter a valid year.'],
                ]);
            }
        }

        if ($startYear !== null && $endYear !== null && $endYear < $startYear) {
            throw ValidationException::withMessages([
                'end_year' => ['The end year must come after the start year.'],
            ]);
        }

        return [
            'school' => Str::limit($school, 160, ''),
            'degree' => JobText::nullify($attributes['degree'] ?? null),
            'field' => JobText::nullify($attributes['field'] ?? null),
            'start_year' => $startYear,
            'end_year' => $endYear,
            'description' => JobText::nullify($attributes['description'] ?? null),
        ];
    }

    /**
     * Link an experience to an existing page only; candidates never create
     * company pages, so a typo cannot fork a brand.
     */
    private function matchCompany(string $name): ?JobCompany
    {
        $slug = Str::slug($name);

        if ($slug === '') {
            return null;
        }

        return JobCompany::query()->where('slug', $slug)->first();
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function normalizeChoices(array $attributes, string $field, array $allowed): array
    {
        if (! array_key_exists($field, $attributes)) {
            return [];
        }

        $values = (array) ($attributes[$field] ?? []);
        $clean = array_values(array_unique(array_map('strval', $values)));

        $invalid = array_diff($clean, $allowed);

        if ($invalid !== []) {
            throw ValidationException::withMessages([
                $field => ['One or more choices are not valid for '.Str::headline($field).'.'],
            ]);
        }

        return [$field => $clean === [] ? null : $clean];
    }

    /**
     * @param  array<int, mixed>  $links
     * @return list<array{label: ?string, url: string}>
     */
    private function normalizeLinks(array $links): array
    {
        $clean = [];

        foreach ($links as $link) {
            if (is_string($link)) {
                $link = ['url' => $link];
            }

            if (! is_array($link)) {
                continue;
            }

            $url = JobText::url($link['url'] ?? null);

            if ($url === null) {
                continue;
            }

            $clean[] = [
                'label' => JobText::nullify($link['label'] ?? null),
                'url' => Str::limit($url, 500, ''),
            ];

            if (count($clean) >= 5) {
                break;
            }
        }

        return $clean;
    }
}
