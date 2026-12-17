<?php

namespace App\Modules\Jobs\Services;

use App\Modules\Jobs\Models\JobAlert;
use App\Modules\Jobs\Models\JobApplication;
use App\Modules\Jobs\Models\JobApplicationEvent;
use App\Modules\Jobs\Models\JobPosting;
use App\Modules\Jobs\Models\JobShare;
use App\Modules\Jobs\Models\SavedJob;
use App\Modules\Jobs\Support\JobResumeStorage;
use App\Modules\Jobs\Support\JobText;
use App\Modules\Learning\Models\CourseCertificate;
use App\Modules\MiniApps\Models\Business;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class JobBoardService
{
    public function __construct(
        private readonly WalletService $wallets,
        private readonly PaymentService $payments,
        private readonly NotificationService $notifications,
        private readonly JobReferralService $referrals,
        private readonly JobCompanyService $companies,
        private readonly JobScreeningService $screening,
        private readonly JobResumeStorage $resumes,
    ) {}

    public function companies(): JobCompanyService
    {
        return $this->companies;
    }

    public function postingFee(): int
    {
        return max(0, (int) config('atutu.jobs.posting_fee', 10000));
    }

    public function renewFee(): int
    {
        return max(0, (int) config('atutu.jobs.renew_fee', 5000));
    }

    public function featuredFee(): int
    {
        return max(0, (int) config('atutu.jobs.featured_fee', 15000));
    }

    public function featuredDays(): int
    {
        return max(1, (int) config('atutu.jobs.featured_days', 14));
    }

    public function reminderDays(): int
    {
        return max(1, (int) config('atutu.jobs.expiry_reminder_days', 3));
    }

    public function alertLimit(): int
    {
        return max(1, (int) config('atutu.jobs.alert_limit', 200));
    }

    public function currency(): string
    {
        return (string) config('atutu.jobs.currency', 'MMK');
    }

    public function defaultPostingDays(): int
    {
        return max(1, (int) config('atutu.jobs.posting_days', 30));
    }

    public function maxPostingDays(): int
    {
        return max($this->defaultPostingDays(), (int) config('atutu.jobs.max_posting_days', 90));
    }

    /**
     * Publish a job posting and charge the posting fee from the employer wallet.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function create(User $employer, array $attributes): JobPosting
    {
        $fee = $this->postingFee();
        $days = (int) ($attributes['expires_in_days'] ?? $this->defaultPostingDays());
        $days = min(max(1, $days), $this->maxPostingDays());
        $business = $this->resolveBusiness($employer, $attributes['business_id'] ?? null);
        $company = $business !== null ? $business->name : trim((string) ($attributes['company'] ?? ''));

        if ($company === '') {
            throw ValidationException::withMessages([
                'company' => ['Choose a business or enter a company name.'],
            ]);
        }

        $applyUrl = JobText::nullify($attributes['apply_url'] ?? null);
        $page = $this->companies->resolve($company, $business, $employer);
        $seniority = JobText::nullify($attributes['seniority_level'] ?? null);

        if ($seniority !== null && ! in_array($seniority, JobPosting::SENIORITY_LEVELS, true)) {
            throw ValidationException::withMessages([
                'seniority_level' => ['Choose a seniority level.'],
            ]);
        }

        $posting = DB::transaction(function () use ($employer, $attributes, $fee, $days, $business, $company, $page, $applyUrl, $seniority): JobPosting {
            $posting = JobPosting::query()->create([
                'user_id' => $employer->id,
                'business_id' => $business?->id,
                'title' => $attributes['title'],
                'slug' => $this->uniqueSlug($attributes['title']),
                'company' => $company,
                'job_company_id' => $page->id,
                'category' => $attributes['category'],
                'location' => $attributes['location'] ?? null,
                'employment_type' => $attributes['employment_type'],
                'workplace_type' => $this->workplaceType($attributes),
                'seniority_level' => $seniority,
                'easy_apply' => $applyUrl === null
                    && $this->screening->enabled()
                    && (bool) ($attributes['easy_apply'] ?? false),
                'resume_required' => $applyUrl === null
                    && (bool) ($attributes['resume_required'] ?? false),
                'description' => $attributes['description'],
                'requirements' => $attributes['requirements'] ?? null,
                'skills' => $this->normalizeSkills($attributes['skills'] ?? []),
                'salary_min' => $attributes['salary_min'] ?? null,
                'salary_max' => $attributes['salary_max'] ?? null,
                'currency' => $this->currency(),
                'is_remote' => (bool) ($attributes['is_remote'] ?? false),
                'contact_email' => $attributes['contact_email'] ?? null,
                'contact_phone' => $attributes['contact_phone'] ?? null,
                'apply_url' => $applyUrl,
                'expires_at' => now()->addDays($days),
                'is_featured' => false,
                'is_active' => true,
                'position' => 0,
                'fee_paid' => $fee,
            ]);

            if ($fee > 0) {
                $payment = $this->charge(
                    $employer,
                    $fee,
                    WalletTransaction::REASON_JOB_POSTING,
                    $posting,
                    'Job posting: '.$posting->title,
                    ['purpose' => 'job_posting', 'job_posting_id' => $posting->id],
                );

                $posting->forceFill(['payment_id' => $payment?->id])->save();
            }

            return $posting->refresh()->load(['employer', 'business']);
        });

        $this->notifyAlertSubscribers($posting);
        $this->companies->notifyFollowers($posting);

        return $posting;
    }

    /**
     * Repost an existing posting as a fresh, paid listing.
     */
    public function repost(User $employer, JobPosting $posting): JobPosting
    {
        if (! $posting->isOwnedBy($employer)) {
            abort(403);
        }

        return $this->create($employer, [
            'title' => $posting->title,
            'company' => $posting->company,
            'business_id' => $posting->business_id,
            'category' => $posting->category,
            'employment_type' => $posting->employment_type,
            'workplace_type' => $posting->workplace(),
            'seniority_level' => $posting->seniority_level,
            'easy_apply' => $posting->easy_apply,
            'resume_required' => $posting->resume_required,
            'location' => $posting->location,
            'description' => $posting->description,
            'requirements' => $posting->requirements,
            'skills' => $posting->skills ?? [],
            'salary_min' => $posting->salary_min,
            'salary_max' => $posting->salary_max,
            'is_remote' => $posting->is_remote,
            'contact_email' => $posting->contact_email,
            'contact_phone' => $posting->contact_phone,
            'apply_url' => $posting->apply_url,
            'expires_in_days' => $this->defaultPostingDays(),
        ]);
    }

    /**
     * Extend (or reactivate) a posting, charging the renewal fee.
     */
    public function renew(User $employer, JobPosting $posting): JobPosting
    {
        if (! $posting->isOwnedBy($employer)) {
            abort(403);
        }

        return DB::transaction(function () use ($employer, $posting): JobPosting {
            $fee = $this->renewFee();
            $base = $posting->expires_at !== null && $posting->expires_at->isFuture()
                ? $posting->expires_at
                : now();

            $payment = $fee > 0 ? $this->charge(
                $employer,
                $fee,
                WalletTransaction::REASON_JOB_RENEWAL,
                $posting,
                'Job renewal: '.$posting->title,
                ['purpose' => 'job_renewal', 'job_posting_id' => $posting->id],
            ) : null;

            $posting->forceFill([
                'expires_at' => $base->copy()->addDays($this->defaultPostingDays()),
                'is_active' => true,
                'renewed_at' => now(),
                'expiry_reminder_sent_at' => null,
                'payment_id' => $payment?->id ?? $posting->payment_id,
            ])->save();

            return $posting->refresh()->load(['employer', 'business']);
        });
    }

    /**
     * Buy a featured boost for a posting.
     */
    public function feature(User $employer, JobPosting $posting): JobPosting
    {
        if (! $posting->isOwnedBy($employer)) {
            abort(403);
        }

        return DB::transaction(function () use ($employer, $posting): JobPosting {
            $fee = $this->featuredFee();

            $payment = $fee > 0 ? $this->charge(
                $employer,
                $fee,
                WalletTransaction::REASON_JOB_FEATURE,
                $posting,
                'Featured job: '.$posting->title,
                ['purpose' => 'job_feature', 'job_posting_id' => $posting->id],
            ) : null;

            $base = $posting->featured_until !== null && $posting->featured_until->isFuture()
                ? $posting->featured_until
                : now();

            $posting->forceFill([
                'is_featured' => true,
                'featured_until' => $base->copy()->addDays($this->featuredDays()),
                'payment_id' => $payment?->id ?? $posting->payment_id,
            ])->save();

            return $posting->refresh()->load(['employer', 'business']);
        });
    }

    public function save(User $user, JobPosting $posting): int
    {
        SavedJob::query()->firstOrCreate([
            'user_id' => $user->id,
            'job_posting_id' => $posting->id,
        ]);

        return SavedJob::query()->where('job_posting_id', $posting->id)->count();
    }

    public function unsave(User $user, JobPosting $posting): int
    {
        SavedJob::query()
            ->where('user_id', $user->id)
            ->where('job_posting_id', $posting->id)
            ->delete();

        return SavedJob::query()->where('job_posting_id', $posting->id)->count();
    }

    public function apply(
        User $applicant,
        JobPosting $posting,
        ?string $coverLetter,
        ?array $certificateIds = null,
        ?JobShare $share = null,
        array $extras = [],
    ): JobApplication {
        if ($posting->isOwnedBy($applicant)) {
            throw ValidationException::withMessages([
                'job' => ['You cannot apply to your own job posting.'],
            ]);
        }

        if (! $posting->isOpen()) {
            throw ValidationException::withMessages([
                'job' => ['This job posting is no longer accepting applications.'],
            ]);
        }

        if (JobApplication::query()
            ->where('job_posting_id', $posting->id)
            ->where('user_id', $applicant->id)
            ->exists()) {
            throw ValidationException::withMessages([
                'job' => ['You have already applied to this job.'],
            ]);
        }

        $via = in_array($extras['via'] ?? '', JobApplication::VIA_TYPES, true)
            ? (string) $extras['via']
            : JobApplication::VIA_MANUAL;

        $resumePath = JobText::nullify($extras['resume_path'] ?? null);
        $resumeName = JobText::nullify($extras['resume_name'] ?? null);
        $snapshot = is_array($extras['snapshot'] ?? null) ? $extras['snapshot'] : null;

        if ($snapshot !== null && ($snapshot['headline'] ?? null) === null && ($snapshot['skills'] ?? []) === []) {
            // A member without a candidate profile has nothing to share, so do
            // not file an empty snapshot the employer would read as a resume.
            $snapshot = null;
        }

        if ($posting->resume_required && $resumePath === null) {
            throw ValidationException::withMessages([
                'resume' => ['This employer requires a resume. Add one to your profile first.'],
            ]);
        }

        // Answers are checked against the posting's live question set before
        // anything is written, so a rejected application leaves no trace.
        $answers = $this->screening->normalize(
            $posting,
            is_array($extras['answers'] ?? null) ? $extras['answers'] : [],
        );

        $certificates = $this->certificatesForApplication($applicant, $certificateIds);

        try {
            $application = DB::transaction(function () use (
                $applicant,
                $posting,
                $coverLetter,
                $certificates,
                $share,
                $via,
                $resumePath,
                $resumeName,
                $snapshot,
                $answers,
            ): JobApplication {
                $application = JobApplication::query()->create([
                    'job_posting_id' => $posting->id,
                    'user_id' => $applicant->id,
                    'job_share_id' => $share?->id,
                    'cover_letter' => $coverLetter,
                    'status' => JobApplication::STATUS_SUBMITTED,
                    'status_changed_at' => now(),
                    'applied_via' => $via,
                    'profile_snapshot' => $snapshot,
                    'tags' => JobText::unique($extras['tags'] ?? [], 10, 40) ?: null,
                ]);

                if ($certificates->isNotEmpty()) {
                    $application->certificates()->sync($certificates->pluck('id')->all());
                }

                if ($resumePath !== null) {
                    $copied = $this->resumes->snapshot($resumePath, (int) $application->id);

                    if ($copied === null) {
                        throw ValidationException::withMessages([
                            'resume' => ['Your resume is no longer available. Upload it again.'],
                        ]);
                    }

                    $application->forceFill([
                        'resume_path' => $copied,
                        'resume_name' => $resumeName,
                    ])->save();
                }

                $this->screening->store($application, $answers);

                return $application;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'job' => ['You have already applied to this job.'],
            ]);
        }

        $this->recordEvent(
            $application,
            JobApplicationEvent::TYPE_SUBMITTED,
            $applicant,
            null,
            JobApplication::STATUS_SUBMITTED,
            'Application submitted.',
        );

        if ($posting->user_id !== null) {
            $this->notifications->notify(
                $posting->user_id,
                'job.application_received',
                'New job application',
                $applicant->displayName().' applied for '.$posting->title.'.',
                [
                    'job_posting_id' => $posting->id,
                    'job_application_id' => $application->id,
                ],
            );
        }

        return $application->load($this->applicationRelations());
    }

    public function close(JobPosting $posting): JobPosting
    {
        if ($posting->is_active) {
            $posting->forceFill(['is_active' => false])->save();
        }

        return $posting->refresh()->load(['employer', 'business']);
    }

    public function updateApplicationStatus(
        User $employer,
        JobApplication $application,
        string $status,
    ): JobApplication {
        if (! $application->job->isOwnedBy($employer)) {
            abort(403);
        }

        return $this->setApplicationStatus($application, $status, $employer);
    }

    public function setApplicationStatus(
        JobApplication $application,
        string $status,
        ?User $actor = null,
        ?string $note = null,
    ): JobApplication {
        if (! in_array($status, JobApplication::STATUSES, true)) {
            throw ValidationException::withMessages([
                'status' => ['Choose a valid application status.'],
            ]);
        }

        if ($application->status !== $status) {
            $from = $application->status;

            $application->forceFill([
                'status' => $status,
                'status_changed_at' => now(),
            ])->save();

            $this->recordEvent(
                $application,
                $status === JobApplication::STATUS_SUBMITTED
                    ? JobApplicationEvent::TYPE_SUBMITTED
                    : JobApplicationEvent::TYPE_STATUS,
                $actor,
                $from,
                $status,
                $note ?? 'Status changed to '.Str::headline($status).'.',
            );

            $this->notifications->notify(
                $application->user_id,
                'job.application_status',
                'Application update: '.Str::headline($status),
                'Your application for '.$application->job->title.' is now '.$status.'.',
                [
                    'job_posting_id' => $application->job_posting_id,
                    'job_application_id' => $application->id,
                    'status' => $status,
                ],
            );

            if ($status === JobApplication::STATUS_HIRED) {
                $this->referrals->rewardForHire($application);
            }

            if ($application->team_id !== null) {
                app(TeamEconomyService::class)->onApplicationStatus($application->refresh(), $status);
            }
        }

        return $application->refresh()->load($this->applicationRelations());
    }

    /**
     * Update private employer notes and interview details.
     *
     * @param  array<string, mixed>  $details
     */
    public function updateApplicationDetails(
        User $employer,
        JobApplication $application,
        array $details,
    ): JobApplication {
        if (! $application->job->isOwnedBy($employer)) {
            abort(403);
        }

        $updates = [];
        $notesTouched = false;

        if (array_key_exists('employer_notes', $details)) {
            $updates['employer_notes'] = $details['employer_notes'] !== null
                ? trim((string) $details['employer_notes'])
                : null;
            $notesTouched = ($application->getAttribute('employer_notes') ?: null) !== $updates['employer_notes'];
        }

        $interviewFields = ['interview_at', 'interview_mode', 'interview_location', 'interview_notes'];
        $interviewTouched = false;

        if (array_key_exists('interview_at', $details)) {
            $updates['interview_at'] = $details['interview_at'] !== null
                ? Carbon::parse((string) $details['interview_at'])
                : null;
        }

        foreach (['interview_mode', 'interview_location', 'interview_notes'] as $field) {
            if (array_key_exists($field, $details)) {
                $value = $details[$field];
                $updates[$field] = $value !== null && $value !== '' ? trim((string) $value) : null;
            }
        }

        foreach ($updates as $field => $value) {
            if (! in_array($field, $interviewFields, true)) {
                continue;
            }

            $same = $field === 'interview_at'
                ? (($application->interview_at === null && $value === null)
                    || ($application->interview_at !== null && $value !== null && $application->interview_at->equalTo($value)))
                : (($application->getAttribute($field) ?: null) === $value);

            if (! $same) {
                $interviewTouched = true;
                break;
            }
        }

        if ($updates === []) {
            return $application->refresh()->load($this->applicationRelations());
        }

        $application->forceFill($updates)->save();

        if ($interviewTouched) {
            $at = $application->interview_at?->copy()->timezone(config('app.timezone'));

            $this->recordEvent(
                $application,
                JobApplicationEvent::TYPE_INTERVIEW,
                $employer,
                null,
                null,
                $at !== null
                    ? 'Interview scheduled for '.$at->format('M j, Y H:i').($application->interview_location ? ' at '.$application->interview_location : '').'.'
                    : 'Interview details cleared.',
            );

            if ($at !== null) {
                $this->notifications->notify(
                    $application->user_id,
                    'job.interview_scheduled',
                    'Interview scheduled',
                    'Your interview for '.$application->job->title.' is on '.$at->format('M j, Y H:i').'.',
                    [
                        'job_posting_id' => $application->job_posting_id,
                        'job_application_id' => $application->id,
                        'interview_at' => $at->toIso8601String(),
                    ],
                );
            }
        } elseif ($notesTouched) {
            $this->recordEvent(
                $application,
                JobApplicationEvent::TYPE_NOTE,
                $employer,
                null,
                null,
                'Employer note updated.',
            );
        }

        return $application->refresh()->load($this->applicationRelations());
    }

    public function withdraw(User $applicant, JobApplication $application): JobApplication
    {
        if ($application->user_id !== $applicant->id) {
            abort(403);
        }

        if (! $application->isWithdrawable()) {
            throw ValidationException::withMessages([
                'status' => ['This application can no longer be withdrawn.'],
            ]);
        }

        $from = $application->status;

        $application->forceFill([
            'status' => JobApplication::STATUS_WITHDRAWN,
            'status_changed_at' => now(),
            'withdrawn_at' => now(),
        ])->save();

        $this->recordEvent(
            $application,
            JobApplicationEvent::TYPE_WITHDRAWN,
            $applicant,
            $from,
            JobApplication::STATUS_WITHDRAWN,
            'Applicant withdrew the application.',
        );

        $employerId = $application->job?->user_id;

        if ($employerId !== null) {
            $this->notifications->notify(
                $employerId,
                'job.application_withdrawn',
                'Application withdrawn',
                $applicant->displayName().' withdrew their application for '.$application->job->title.'.',
                [
                    'job_posting_id' => $application->job_posting_id,
                    'job_application_id' => $application->id,
                ],
            );
        }

        return $application->refresh()->load($this->applicationRelations());
    }

    /**
     * Send the employer an expiry reminder and mark it as sent.
     */
    public function sendExpiryReminders(int $days): int
    {
        $days = max(1, $days);
        $sent = 0;

        JobPosting::query()
            ->where('is_active', true)
            ->whereNotNull('user_id')
            ->whereNotNull('expires_at')
            ->whereNull('expiry_reminder_sent_at')
            ->whereBetween('expires_at', [now(), now()->addDays($days)])
            ->orderBy('id')
            ->chunkById(100, function ($postings) use (&$sent): void {
                foreach ($postings as $posting) {
                    $this->notifications->notify(
                        (int) $posting->user_id,
                        'job.expiring',
                        'Job posting expiring soon',
                        $posting->title.' expires on '.$posting->expires_at?->format('M j, Y').'. Renew it to keep receiving applications.',
                        [
                            'job_posting_id' => $posting->id,
                            'expires_at' => $posting->expires_at?->toIso8601String(),
                        ],
                    );

                    $posting->forceFill(['expiry_reminder_sent_at' => now()])->save();
                    $sent++;
                }
            });

        return $sent;
    }

    /**
     * Clear expired featured boosts. Returns the number cleared.
     */
    public function clearExpiredFeatures(): int
    {
        return JobPosting::query()
            ->where('is_featured', true)
            ->whereNotNull('featured_until')
            ->where('featured_until', '<', now())
            ->update(['is_featured' => false, 'featured_until' => null]);
    }

    /**
     * Notify enabled saved-search alerts about a freshly published posting.
     *
     * Every match is sent the same message, so the list is collected and delivered
     * as one bulk write instead of a per-alert insert in the publish request, which
     * at the default limit cost several hundred queries before the member saw a
     * confirmation. Matching stays in PHP because a saved keyword list is compared
     * against the posting's whole text, and the limit still counts alerts.
     */
    public function notifyAlertSubscribers(JobPosting $posting): int
    {
        if ($posting->user_id === null) {
            return 0;
        }

        $limit = $this->alertLimit();
        $matched = [];

        JobAlert::query()
            ->where('enabled', true)
            ->where('user_id', '!=', $posting->user_id)
            ->orderBy('id')
            ->chunkById(200, function ($alerts) use ($posting, $limit, &$matched): void {
                if (count($matched) >= $limit) {
                    return;
                }

                foreach ($alerts as $alert) {
                    if (count($matched) >= $limit) {
                        return;
                    }

                    if (! $this->alertMatches($alert, $posting)) {
                        continue;
                    }

                    $matched[] = $alert;
                }
            });

        if ($matched === []) {
            return 0;
        }

        $ids = array_map(static fn (JobAlert $alert): int => (int) $alert->id, $matched);

        $this->notifications->notifyMany(
            array_map(static fn (JobAlert $alert): int => (int) $alert->user_id, $matched),
            'job.alert',
            'New job matches your alert',
            $posting->title.' at '.$posting->company.' in '.($posting->location ?: 'Myanmar').'.',
            [
                'job_posting_id' => $posting->id,
                'category' => $posting->category,
            ],
        );

        JobAlert::query()->whereIn('id', $ids)->update(['last_notified_at' => now()]);

        return count($matched);
    }

    private function alertMatches(JobAlert $alert, JobPosting $posting): bool
    {
        $categories = $alert->categories ?? [];

        if ($categories !== [] && ! in_array($posting->category, $categories, true)) {
            return false;
        }

        $types = $alert->employment_types ?? [];

        if ($types !== [] && ! in_array($posting->employment_type, $types, true)) {
            return false;
        }

        if ($alert->remote_only && ! $posting->is_remote) {
            return false;
        }

        $keywords = trim((string) $alert->keywords);

        if ($keywords === '') {
            return true;
        }

        $haystack = Str::lower(implode(' ', array_filter([
            $posting->title,
            $posting->company,
            $posting->location,
            $posting->description,
            implode(' ', $posting->skills ?? []),
        ])));

        foreach (preg_split('/[\s,]+/', Str::lower($keywords), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            if (mb_strlen($word) < 2) {
                continue;
            }

            if (str_contains($haystack, $word)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, mixed>  $skills
     * @return list<string>
     */
    public function normalizeSkills(array $skills): array
    {
        $normalized = [];

        foreach ($skills as $skill) {
            $value = Str::lower(trim((string) $skill));

            if ($value === '' || mb_strlen($value) > 40 || in_array($value, $normalized, true)) {
                continue;
            }

            $normalized[] = $value;

            if (count($normalized) >= 12) {
                break;
            }
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function charge(
        User $user,
        int $amount,
        string $reason,
        Model $reference,
        string $description,
        array $metadata,
    ): ?Payment {
        if ($amount <= 0) {
            return null;
        }

        $this->wallets->debit($user, $amount, $reason, $reference, $description, $metadata);

        return $this->payments->recordWalletCharge($user, $amount, $description, $reference, $metadata);
    }

    private function recordEvent(
        JobApplication $application,
        string $type,
        ?User $actor,
        ?string $fromStatus,
        ?string $toStatus,
        ?string $message,
    ): JobApplicationEvent {
        return JobApplicationEvent::query()->create([
            'job_application_id' => $application->id,
            'actor_id' => $actor?->id,
            'type' => $type,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'message' => $message,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function workplaceType(array $attributes): string
    {
        $type = (string) ($attributes['workplace_type'] ?? '');

        if (in_array($type, JobPosting::WORKPLACE_TYPES, true)) {
            return $type;
        }

        return ($attributes['is_remote'] ?? false)
            ? JobPosting::WORKPLACE_REMOTE
            : JobPosting::WORKPLACE_ONSITE;
    }

    private function resolveBusiness(User $employer, mixed $businessId): ?Business
    {
        if ($businessId === null || $businessId === '') {
            return null;
        }

        $business = Business::query()
            ->whereKey((int) $businessId)
            ->whereHas('vendors', fn (Builder $query) => $query->where('user_id', $employer->id))
            ->first();

        if ($business === null) {
            abort(403, 'You do not manage this business.');
        }

        if (! $business->is_active) {
            throw ValidationException::withMessages([
                'business_id' => ['This business is not active.'],
            ]);
        }

        return $business;
    }

    /**
     * @return list<string>
     */
    public function applicationRelations(): array
    {
        return [
            'job.business',
            'job.companyProfile',
            'user',
            'team',
            'teamEngagement',
            'answers',
            'certificates.course',
            'certificates.business',
            'certificates.issuer',
        ];
    }

    /**
     * Resolve the learning certificates an applicant wants to show. When no
     * selection is sent, every valid certificate is attached so existing
     * clients automatically surface their learning record.
     *
     * @param  array<int, mixed>|null  $certificateIds
     * @return Collection<int, CourseCertificate>
     */
    private function certificatesForApplication(User $applicant, ?array $certificateIds): Collection
    {
        $query = CourseCertificate::query()
            ->where('user_id', $applicant->id)
            ->valid();

        if ($certificateIds === null) {
            return $query->latest('issued_at')->limit(12)->get();
        }

        $ids = collect($certificateIds)
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return collect();
        }

        $certificates = $query->whereIn('id', $ids->all())->get();

        if ($certificates->count() !== $ids->count()) {
            throw ValidationException::withMessages([
                'certificate_ids' => ['One or more certificates are invalid or do not belong to you.'],
            ]);
        }

        return $certificates;
    }

    private function uniqueSlug(string $title): string
    {
        $base = Str::slug($title);
        $base = $base === '' ? 'job' : $base;

        $slug = $base;
        $suffix = 2;

        while (JobPosting::query()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$suffix;
            $suffix++;
        }

        return $slug;
    }
}
