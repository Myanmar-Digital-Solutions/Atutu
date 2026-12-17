<?php

namespace App\Modules\Jobs\Services;

use App\Modules\Jobs\Models\JobCompany;
use App\Modules\Jobs\Models\JobCompanyFollow;
use App\Modules\Jobs\Models\JobPosting;
use App\Modules\Jobs\Support\JobCompanyMediaStorage;
use App\Modules\Jobs\Support\JobText;
use App\Modules\MiniApps\Models\Business;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class JobCompanyService
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly JobCompanyMediaStorage $media,
    ) {}

    public function listLimit(): int
    {
        return max(1, (int) config('atutu.jobs.companies.list_limit', 20));
    }

    public function notificationsEnabled(): bool
    {
        return (bool) config('atutu.jobs.companies.notify_followers', true);
    }

    /**
     * Find the page a typed-in company name refers to, creating one the first
     * time an employer uses a name. Business-linked postings reuse the page
     * already attached to that business.
     */
    public function resolve(string $name, ?Business $business = null, ?User $creator = null): JobCompany
    {
        if ($business !== null) {
            $linked = JobCompany::query()->where('business_id', $business->id)->first();

            if ($linked !== null) {
                return $linked;
            }
        }

        $clean = trim($name);
        $slug = Str::slug($clean);

        if ($slug !== '') {
            $match = JobCompany::query()->where('slug', $slug)->first();

            if ($match !== null) {
                return $this->attachBusiness($match, $business);
            }
        }

        $byName = JobCompany::query()
            ->whereRaw('LOWER(name) = ?', [Str::lower($clean)])
            ->orderBy('id')
            ->first();

        if ($byName !== null) {
            return $this->attachBusiness($byName, $business);
        }

        return JobCompany::query()->create([
            'name' => $clean,
            'slug' => $this->uniqueSlug($clean),
            'industry' => $business?->category,
            'business_id' => $business?->id,
            'created_by' => $creator?->id,
            'is_active' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(JobCompany $company, array $attributes): JobCompany
    {
        $updates = [];

        foreach (['tagline', 'description', 'headquarters', 'industry'] as $field) {
            if (array_key_exists($field, $attributes)) {
                $updates[$field] = JobText::nullify($attributes[$field]);
            }
        }

        if (array_key_exists('website_url', $attributes)) {
            $updates['website_url'] = JobText::url($attributes['website_url']);
        }

        if (array_key_exists('company_size', $attributes)) {
            $size = JobText::nullify($attributes['company_size']);

            if ($size !== null && ! in_array($size, JobCompany::SIZES, true)) {
                throw ValidationException::withMessages([
                    'company_size' => ['Choose a company size.'],
                ]);
            }

            $updates['company_size'] = $size ?? JobCompany::SIZE_UNKNOWN;
        }

        if (array_key_exists('founded_year', $attributes)) {
            $year = $attributes['founded_year'];
            $updates['founded_year'] = ($year === null || $year === '') ? null : (int) $year;

            if ($updates['founded_year'] !== null
                && ($updates['founded_year'] < 1800 || $updates['founded_year'] > (int) now()->format('Y'))) {
                throw ValidationException::withMessages([
                    'founded_year' => ['Enter a valid founding year.'],
                ]);
            }
        }

        if (array_key_exists('specialties', $attributes)) {
            $cap = max(1, (int) config('atutu.jobs.companies.max_specialties', 8));
            $specialties = JobText::unique((array) ($attributes['specialties'] ?? []), $cap, 60);

            if (count($specialties) > $cap) {
                throw ValidationException::withMessages([
                    'specialties' => ['Add at most '.$cap.' specialties.'],
                ]);
            }

            $updates['specialties'] = $specialties;
        }

        if ($updates !== []) {
            $company->forceFill($updates)->save();
        }

        return $company->refresh();
    }

    public function assertManages(JobCompany $company, User $user): void
    {
        if (! $company->manages($user)) {
            abort(403, 'You do not manage this company page.');
        }
    }

    public function follow(JobCompany $company, User $user, bool $notify = true): int
    {
        JobCompanyFollow::query()->updateOrCreate(
            [
                'job_company_id' => $company->id,
                'user_id' => $user->id,
            ],
            ['notify' => $notify],
        );

        return $this->followersCount($company);
    }

    public function unfollow(JobCompany $company, User $user): int
    {
        JobCompanyFollow::query()
            ->where('job_company_id', $company->id)
            ->where('user_id', $user->id)
            ->delete();

        return $this->followersCount($company);
    }

    public function followersCount(JobCompany $company): int
    {
        return JobCompanyFollow::query()->where('job_company_id', $company->id)->count();
    }

    /**
     * Tell a company's followers that it published a job.
     *
     * The message depends only on the posting, so the follower list is delivered as
     * one bulk write instead of an insert per follower — the publish request used to
     * carry all of them.
     *
     * @return Collection<int, int>
     */
    public function notifyFollowers(JobPosting $posting): Collection
    {
        if ($posting->job_company_id === null || ! $this->notificationsEnabled()) {
            return collect();
        }

        $followers = collect();
        $seen = [];

        JobCompanyFollow::query()
            ->where('job_company_id', $posting->job_company_id)
            ->where('notify', true)
            ->where('user_id', '!=', $posting->user_id)
            ->orderBy('id')
            ->chunkById(200, function ($follows) use ($followers, &$seen): void {
                foreach ($follows as $follow) {
                    if (isset($seen[$follow->user_id])) {
                        continue;
                    }

                    $seen[$follow->user_id] = true;

                    $followers->push($follow);
                }
            });

        if ($followers->isEmpty()) {
            return $followers;
        }

        $this->notifications->notifyMany(
            $followers->map(static fn (JobCompanyFollow $follow): int => (int) $follow->user_id)->all(),
            'job.company_new_job',
            'New job at '.$posting->company,
            $posting->title.' in '.($posting->location ?: 'Myanmar').'.',
            [
                'job_posting_id' => $posting->id,
                'job_company_id' => $posting->job_company_id,
            ],
        );

        JobCompanyFollow::query()
            ->whereIn('id', $followers->map(static fn (JobCompanyFollow $follow): int => (int) $follow->id)->all())
            ->update(['last_notified_at' => now()]);

        return $followers->map(static fn (JobCompanyFollow $follow): int => (int) $follow->user_id)->values();
    }

    public function storeMedia(JobCompany $company, UploadedFile $file, string $kind): JobCompany
    {
        $current = $kind === 'cover' ? $company->cover_path : $company->logo_path;
        $path = $this->media->store($file, (int) $company->id, $kind);

        $company->forceFill([$kind === 'cover' ? 'cover_path' : 'logo_path' => $path])->save();

        if ($kind === 'cover') {
            $company->cover_path = $path;
        } else {
            $company->logo_path = $path;
        }

        $this->media->delete($current);

        return $company->refresh();
    }

    public function mediaUrl(?string $path): ?string
    {
        return $this->media->url($path);
    }

    public function postingsQuery(JobCompany $company): Builder
    {
        return JobPosting::query()
            ->visible()
            ->where('job_company_id', $company->id);
    }

    /**
     * Locations the company hires in, most openings first.
     *
     * @return list<array{value: string, count: int}>
     */
    public function locations(JobCompany $company): array
    {
        return $this->postingsQuery($company)
            ->whereNotNull('location')
            ->where('location', '!=', '')
            ->selectRaw('location, COUNT(*) as total')
            ->groupBy('location')
            ->orderByDesc('total')
            ->limit(8)
            ->get()
            ->map(fn ($row): array => ['value' => (string) $row->location, 'count' => (int) $row->total])
            ->values()
            ->all();
    }

    /**
     * Other pages in the same industry with open roles.
     *
     * @return Collection<int, JobCompany>
     */
    public function similar(JobCompany $company, int $limit = 4): Collection
    {
        return JobCompany::query()
            ->active()
            ->whereKeyNot($company->id)
            ->when($company->industry !== null, fn (Builder $query) => $query->where('industry', $company->industry))
            ->whereHas('postings', fn (Builder $query) => $query->visible())
            ->withCount(['postings as open_postings_count' => fn (Builder $query) => $query->visible()])
            ->orderByDesc('open_postings_count')
            ->orderBy('name')
            ->limit(max(1, $limit))
            ->get();
    }

    public function followedBy(User $user, int $limit = 20): Collection
    {
        return JobCompany::query()
            ->active()
            ->whereIn('id', JobCompanyFollow::query()
                ->where('user_id', $user->id)
                ->orderByDesc('id')
                ->limit($limit)
                ->pluck('job_company_id'))
            ->withCount(['postings as open_postings_count' => fn (Builder $query) => $query->visible()])
            ->orderBy('name')
            ->get();
    }

    private function attachBusiness(JobCompany $company, ?Business $business): JobCompany
    {
        if ($business !== null && $company->business_id === null) {
            $company->forceFill([
                'business_id' => $business->id,
                'industry' => $company->industry ?? $business->category,
            ])->save();

            $company->refresh();
        }

        return $company;
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name);
        $base = $base === '' ? 'company' : $base;

        $slug = $base;
        $suffix = 2;

        while (JobCompany::query()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$suffix;
            $suffix++;
        }

        return $slug;
    }
}
