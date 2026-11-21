<?php

namespace App\Modules\Jobs\Services;

use App\Modules\HireMe\Models\HireBid;
use App\Modules\HireMe\Models\HireInvoice;
use App\Modules\HireMe\Models\HireServiceRequest;
use App\Modules\Jobs\Models\JobApplication;
use App\Modules\Jobs\Models\JobPosting;
use App\Modules\Jobs\Models\JobTeam;
use App\Modules\Jobs\Models\JobTeamEarning;
use App\Modules\Jobs\Models\JobTeamEngagement;
use App\Modules\Jobs\Models\JobTeamMember;
use App\Modules\Jobs\Models\JobTeamReview;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The crew economy: crews apply to jobs and bid on HireMe! requests as one
 * unit, settlements fan out into member wallets, and employers review the
 * crew. All money movements reuse the wallet ledger; this service only decides
 * who is paid and records the crew-level audit rows.
 */
class TeamEconomyService
{
    public function __construct(
        private readonly JobTeamService $teams,
        private readonly JobBoardService $jobs,
        private readonly WalletService $wallets,
        private readonly NotificationService $notifications,
    ) {}

    public function payoutEnabled(): bool
    {
        return (bool) config('atutu.jobs.teams.payout_enabled', true);
    }

    /**
     * A crew applies to a job posting. The application is still a normal job
     * application (so the employer's existing inbox works); the engagement
     * carries the crew and a frozen payout plan.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function applyToJob(User $actor, JobTeam $team, JobPosting $job, array $attributes): JobTeamEngagement
    {
        $this->assertCrewCanWork($team);
        $this->assertActiveMember($team, $actor);

        if ($job->isOwnedBy($actor)) {
            throw ValidationException::withMessages([
                'job' => ['You cannot apply to your own job posting.'],
            ]);
        }

        $alreadyApplied = JobApplication::query()
            ->where('job_posting_id', $job->id)
            ->where(function ($query) use ($team, $actor): void {
                $query->where('user_id', $actor->id)
                    ->orWhere('team_id', $team->id);
            })
            ->exists();

        if ($alreadyApplied) {
            throw ValidationException::withMessages([
                'job' => ['This crew has already applied to this job.'],
            ]);
        }

        $engagement = DB::transaction(function () use ($actor, $team, $job, $attributes): JobTeamEngagement {
            $engagement = JobTeamEngagement::query()->create([
                'team_id' => $team->id,
                'job_posting_id' => $job->id,
                'lead_user_id' => $team->owner_id,
                'applied_by' => $actor->id,
                'kind' => JobTeamEngagement::KIND_JOB,
                'status' => JobTeamEngagement::STATUS_APPLIED,
                'message' => $attributes['message'] ?? null,
                'proposed_amount' => $attributes['proposed_amount'] ?? null,
                'currency' => $job->currency ?? $this->teams->defaultCurrency(),
                'payout_plan' => $this->teams->payoutPlan($team),
                'applied_at' => now(),
            ]);

            $application = $this->jobs->apply(
                $actor,
                $job,
                $attributes['cover_letter'] ?? $attributes['message'] ?? null,
                $attributes['certificate_ids'] ?? null,
            );

            $application->forceFill(['team_id' => $team->id])->save();

            $engagement->forceFill([
                'job_application_id' => $application->id,
                'metadata' => ['job_application_id' => $application->id],
            ])->save();

            return $engagement;
        });

        if ($team->owner_id !== $actor->id) {
            $this->notifications->notify(
                $team->owner_id,
                'job.team_engagement_applied',
                'Crew applied to a job',
                $actor->displayName().' applied to '.$job->title.' for '.$team->name.'.',
                ['team_id' => $team->id, 'job_posting_id' => $job->id, 'engagement_id' => $engagement->id],
            );
        }

        return $engagement->refresh()->load(['team', 'job', 'lead', 'applicant']);
    }

    /**
     * A crew bids on a HireMe! request. The bid is created by HireMeService so
     * the approved-profile and profession checks stay in one place; attaching
     * the crew happens here.
     */
    public function attachBid(User $actor, HireBid $bid, JobTeam $team, ?int $proposedAmount = null): JobTeamEngagement
    {
        $this->assertCrewCanWork($team);
        $this->assertActiveMember($team, $actor);

        $request = $bid->serviceRequest;

        if ($request === null) {
            throw ValidationException::withMessages([
                'bid' => ['This offer is not linked to a request.'],
            ]);
        }

        if ($this->teamHasMember($team, (int) $request->customer_id)) {
            throw ValidationException::withMessages([
                'team' => ['This crew cannot bid on a request from one of its own members.'],
            ]);
        }

        if (JobTeamEngagement::query()
            ->where('team_id', $team->id)
            ->where('hire_request_id', $request->id)
            ->whereIn('status', [
                JobTeamEngagement::STATUS_APPLIED,
                JobTeamEngagement::STATUS_ACCEPTED,
                JobTeamEngagement::STATUS_IN_PROGRESS,
            ])
            ->exists()) {
            throw ValidationException::withMessages([
                'team' => ['This crew already has an active offer on this request.'],
            ]);
        }

        return DB::transaction(function () use ($actor, $bid, $team, $request, $proposedAmount): JobTeamEngagement {
            $bid->forceFill(['team_id' => $team->id])->save();

            $engagement = JobTeamEngagement::query()->create([
                'team_id' => $team->id,
                'hire_request_id' => $request->id,
                'hire_bid_id' => $bid->id,
                'lead_user_id' => $team->owner_id,
                'applied_by' => $actor->id,
                'kind' => JobTeamEngagement::KIND_HIRE,
                'status' => JobTeamEngagement::STATUS_APPLIED,
                'message' => $bid->message,
                'proposed_amount' => $proposedAmount ?? (int) $bid->amount,
                'currency' => $bid->currency ?: $request->currency ?: $this->teams->defaultCurrency(),
                'payout_plan' => $this->teams->payoutPlan($team),
                'applied_at' => now(),
            ]);

            if ($team->owner_id !== $actor->id) {
                $this->notifications->notify(
                    $team->owner_id,
                    'job.team_engagement_bid',
                    'Crew placed an offer',
                    $actor->displayName().' offered '.$team->name.' for '.$request->title.'.',
                    ['team_id' => $team->id, 'service_request_id' => $request->id, 'engagement_id' => $engagement->id],
                );
            }

            return $engagement;
        });
    }

    /**
     * Called by the hire flow when a customer accepts a bid.
     */
    public function onBidAccepted(HireServiceRequest $request, HireBid $bid): void
    {
        if ($bid->team_id === null) {
            return;
        }

        $team = JobTeam::query()->find($bid->team_id);

        if ($team === null) {
            return;
        }

        if ((int) $request->team_id !== (int) $team->id) {
            $request->forceFill(['team_id' => $team->id])->save();
        }

        $engagement = JobTeamEngagement::query()
            ->where('hire_bid_id', $bid->id)
            ->latest('id')
            ->first();

        if ($engagement === null) {
            $engagement = JobTeamEngagement::query()->create([
                'team_id' => $team->id,
                'hire_request_id' => $request->id,
                'hire_bid_id' => $bid->id,
                'lead_user_id' => $team->owner_id,
                'applied_by' => $bid->professional_id,
                'kind' => JobTeamEngagement::KIND_HIRE,
                'status' => JobTeamEngagement::STATUS_APPLIED,
                'proposed_amount' => (int) $bid->amount,
                'currency' => $bid->currency ?: $request->currency ?: $this->teams->defaultCurrency(),
                'payout_plan' => $this->teams->payoutPlan($team),
                'applied_at' => now(),
            ]);
        }

        $engagement->forceFill([
            'status' => JobTeamEngagement::STATUS_ACCEPTED,
            'agreed_amount' => (int) $bid->amount,
            'accepted_at' => now(),
            'payout_plan' => $engagement->payout_plan ?: $this->teams->payoutPlan($team),
        ])->save();

        $this->notifications->notifyMany(
            $this->activeMemberIds($team),
            'job.team_engagement_accepted',
            'Crew hired',
            $team->name.' was hired for '.$request->title.'. The payout will be split by your crew plan.',
            ['team_id' => $team->id, 'service_request_id' => $request->id, 'engagement_id' => $engagement->id],
        );
    }

    /**
     * Called by the job board when an application changes status.
     */
    public function onApplicationStatus(JobApplication $application, string $status): void
    {
        if ($application->team_id === null) {
            return;
        }

        $engagement = JobTeamEngagement::query()
            ->where('team_id', $application->team_id)
            ->where('job_posting_id', $application->job_posting_id)
            ->latest('id')
            ->first();

        if ($engagement === null) {
            return;
        }

        $updates = ['metadata' => [...($engagement->metadata ?? []), 'job_application_id' => $application->id]];

        if ($status === JobApplication::STATUS_HIRED) {
            $updates += [
                'status' => JobTeamEngagement::STATUS_ACCEPTED,
                'accepted_at' => now(),
                'agreed_amount' => $engagement->agreed_amount
                    ?? ($application->job?->salary_min !== null ? (int) $application->job->salary_min : null),
            ];
        } elseif ($status === JobApplication::STATUS_REJECTED) {
            $updates['status'] = JobTeamEngagement::STATUS_DECLINED;
        } elseif ($status === JobApplication::STATUS_WITHDRAWN) {
            $updates['status'] = JobTeamEngagement::STATUS_WITHDRAWN;
            $updates['withdrawn_at'] = now();
        }

        $engagement->forceFill($updates)->save();

        if ($status === JobApplication::STATUS_HIRED) {
            $team = $engagement->team;

            if ($team !== null) {
                $this->notifications->notifyMany(
                    $this->activeMemberIds($team),
                    'job.team_engagement_hired',
                    'Crew hired',
                    $team->name.' was hired for '.$application->job?->title.'.',
                    [
                        'team_id' => $team->id,
                        'job_posting_id' => $application->job_posting_id,
                        'engagement_id' => $engagement->id,
                    ],
                );
            }
        }
    }

    public function withdraw(User $actor, JobTeamEngagement $engagement): JobTeamEngagement
    {
        $team = $engagement->team()->firstOrFail();

        $this->assertActiveMember($team, $actor);

        if ($engagement->status !== JobTeamEngagement::STATUS_APPLIED) {
            throw ValidationException::withMessages([
                'engagement' => ['Only an open application can be withdrawn.'],
            ]);
        }

        DB::transaction(function () use ($actor, $engagement): void {
            if ($engagement->kind === JobTeamEngagement::KIND_JOB && $engagement->job_posting_id !== null) {
                $application = JobApplication::query()
                    ->where('job_posting_id', $engagement->job_posting_id)
                    ->where('team_id', $engagement->team_id)
                    ->latest('id')
                    ->first();

                if ($application !== null && $application->isWithdrawable()) {
                    $this->jobs->withdraw(
                        User::query()->findOrFail((int) $application->user_id),
                        $application,
                    );
                }
            }

            if ($engagement->kind === JobTeamEngagement::KIND_HIRE && $engagement->hire_bid_id !== null) {
                $bid = HireBid::query()->find($engagement->hire_bid_id);

                if ($bid !== null && $bid->isPending()) {
                    $bid->forceFill([
                        'status' => HireBid::STATUS_WITHDRAWN,
                        'responded_at' => now(),
                    ])->save();
                }
            }

            $engagement->forceFill([
                'status' => JobTeamEngagement::STATUS_WITHDRAWN,
                'withdrawn_at' => now(),
            ])->save();
        });

        return $engagement->refresh()->load(['team', 'job', 'hireRequest', 'bid']);
    }

    /**
     * Fan a settled invoice payout out to the crew. This runs inside the
     * caller's DB transaction and is idempotent through the unique
     * (invoice_id, user_id) index on job_team_earnings.
     *
     * @return array<string, mixed>|null
     */
    public function settleInvoiceTeam(HireInvoice $invoice, int $payout, bool $walletSettled): ?array
    {
        if ($invoice->team_id === null || ! $this->payoutEnabled()) {
            return null;
        }

        $team = JobTeam::query()->find($invoice->team_id);

        if ($team === null) {
            return null;
        }

        $acceptedBidId = $invoice->serviceRequest?->accepted_bid_id;

        $engagement = JobTeamEngagement::query()
            ->where('team_id', $team->id)
            ->where(function ($query) use ($invoice, $acceptedBidId): void {
                $query->where('hire_request_id', $invoice->service_request_id);

                if ($acceptedBidId !== null) {
                    $query->orWhere('hire_bid_id', (int) $acceptedBidId);
                }
            })
            ->latest('id')
            ->first();

        if ($engagement === null) {
            $engagement = JobTeamEngagement::query()
                ->where('team_id', $team->id)
                ->where('kind', JobTeamEngagement::KIND_HIRE)
                ->latest('id')
                ->first();
        }

        $plan = $engagement?->payout_plan;

        if (! is_array($plan) || $plan === []) {
            $plan = $this->teams->payoutPlan($team);
        }

        $shares = $this->teams->splitAmount($payout, $plan);

        if ($shares === []) {
            return null;
        }

        $shares = $this->foldMissingMembers($shares, (int) $team->owner_id);
        $wasCompleted = $engagement?->status === JobTeamEngagement::STATUS_COMPLETED;
        $credited = 0;
        $leadAmount = 0;
        $result = [];

        foreach ($shares as $share) {
            $userId = (int) $share['user_id'];

            if ($share['amount'] <= 0) {
                continue;
            }

            $user = User::query()->find($userId);

            if ($user === null) {
                continue;
            }

            $earning = JobTeamEarning::query()->firstOrCreate(
                ['invoice_id' => $invoice->id, 'user_id' => $userId],
                [
                    'team_id' => $team->id,
                    'engagement_id' => $engagement?->id,
                    'role' => $share['role'],
                    'bps' => $share['bps'],
                    'amount' => $share['amount'],
                    'currency' => $invoice->currency,
                    'status' => $walletSettled ? JobTeamEarning::STATUS_PAID : JobTeamEarning::STATUS_EXTERNAL,
                    'paid_at' => $walletSettled ? now() : null,
                    'metadata' => [
                        'invoice_number' => $invoice->number,
                        'settlement_mode' => $walletSettled ? 'wallet' : 'external',
                    ],
                ],
            );

            if ($earning->wasRecentlyCreated && $walletSettled) {
                $transaction = $this->wallets->credit(
                    $user,
                    (int) $share['amount'],
                    WalletTransaction::REASON_TEAM_EARNING,
                    $invoice,
                    'Crew payout: '.$invoice->number,
                    [
                        'purpose' => 'team_payout',
                        'invoice_id' => $invoice->id,
                        'service_request_id' => $invoice->service_request_id,
                        'team_id' => $team->id,
                        'engagement_id' => $engagement?->id,
                        'bps' => $share['bps'],
                        'role' => $share['role'],
                    ],
                );

                $earning->forceFill(['wallet_transaction_id' => $transaction->id])->save();
                $credited += (int) $share['amount'];
            }

            if ($share['role'] === JobTeamEarning::ROLE_LEAD || $userId === (int) $team->owner_id) {
                $leadAmount += (int) $share['amount'];
            }

            $result[] = [
                'user_id' => $userId,
                'role' => $share['role'],
                'bps' => $share['bps'],
                'amount' => (int) $share['amount'],
                'status' => $earning->status,
            ];
        }

        if ($engagement !== null) {
            $engagement->forceFill([
                'status' => JobTeamEngagement::STATUS_COMPLETED,
                'completed_at' => $engagement->completed_at ?? now(),
                'accepted_at' => $engagement->accepted_at ?? now(),
                'gross' => (int) $invoice->total,
                'platform_fee' => (int) $invoice->platform_fee,
                'net' => $payout,
                'agreed_amount' => $engagement->agreed_amount ?? $payout,
            ])->save();
        }

        if (! $wasCompleted) {
            $team->forceFill([
                'total_earnings' => (int) $team->total_earnings + $payout,
                'completed_engagements' => (int) $team->completed_engagements + 1,
            ])->save();

            $memberIds = JobTeamMember::query()
                ->where('team_id', $team->id)
                ->whereIn('user_id', array_column($result, 'user_id'))
                ->pluck('id')
                ->all();

            if ($memberIds !== []) {
                JobTeamMember::query()->whereIn('id', $memberIds)->increment('completed_count');
            }
        }

        return [
            'distributed' => true,
            'team_id' => $team->id,
            'engagement_id' => $engagement?->id,
            'shares' => $result,
            'wallet_credited' => $credited,
            'lead_amount' => $leadAmount,
        ];
    }

    /**
     * @param  list<array{user_id: int, role: string, bps: int, amount: int}>  $shares
     * @return list<array{user_id: int, role: string, bps: int, amount: int}>
     */
    private function foldMissingMembers(array $shares, int $leadId): array
    {
        $existing = User::query()
            ->whereIn('id', array_column($shares, 'user_id'))
            ->pluck('id')
            ->all();

        $orphaned = 0;
        $kept = [];

        foreach ($shares as $share) {
            if (! in_array((int) $share['user_id'], $existing, true)) {
                $orphaned += (int) $share['amount'];
                continue;
            }

            $kept[] = $share;
        }

        if ($orphaned === 0) {
            return $kept;
        }

        foreach ($kept as $index => $share) {
            if ((int) $share['user_id'] === $leadId) {
                $kept[$index]['amount'] += $orphaned;

                return $kept;
            }
        }

        $kept[] = [
            'user_id' => $leadId,
            'role' => JobTeamEarning::ROLE_LEAD,
            'bps' => 0,
            'amount' => $orphaned,
        ];

        return $kept;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function review(User $actor, JobTeamEngagement $engagement, array $attributes): JobTeamReview
    {
        if ($engagement->status !== JobTeamEngagement::STATUS_COMPLETED) {
            throw ValidationException::withMessages([
                'engagement' => ['Only completed work can be reviewed.'],
            ]);
        }

        if (! $this->isEmployer($actor, $engagement)) {
            abort(403);
        }

        if (JobTeamReview::query()
            ->where('engagement_id', $engagement->id)
            ->where('author_id', $actor->id)
            ->exists()) {
            throw ValidationException::withMessages([
                'review' => ['You already reviewed this crew engagement.'],
            ]);
        }

        $rating = (int) $attributes['rating'];

        if ($rating < 1 || $rating > 5) {
            throw ValidationException::withMessages([
                'rating' => ['Choose a rating between 1 and 5.'],
            ]);
        }

        $review = JobTeamReview::query()->create([
            'team_id' => $engagement->team_id,
            'engagement_id' => $engagement->id,
            'job_posting_id' => $engagement->job_posting_id,
            'invoice_id' => $this->invoiceFor($engagement)?->id,
            'author_id' => $actor->id,
            'rating' => $rating,
            'work_quality' => $this->optionalRating($attributes['work_quality'] ?? null),
            'timeliness' => $this->optionalRating($attributes['timeliness'] ?? null),
            'communication' => $this->optionalRating($attributes['communication'] ?? null),
            'comment' => isset($attributes['comment']) ? trim((string) $attributes['comment']) : null,
            'status' => JobTeamReview::STATUS_PUBLISHED,
        ]);

        $team = $engagement->team()->first();

        if ($team !== null) {
            $this->teams->recalculateRating($team);

            $this->notifications->notify(
                $team->owner_id,
                'job.team_review',
                'New crew review',
                $actor->displayName().' rated '.$team->name.' '.$rating.'/5.',
                ['team_id' => $team->id, 'review_id' => $review->id, 'rating' => $rating],
            );
        }

        return $review->load(['team', 'author', 'engagement']);
    }

    public function moderateReview(JobTeamReview $review, bool $published): JobTeamReview
    {
        $review->forceFill([
            'status' => $published ? JobTeamReview::STATUS_PUBLISHED : JobTeamReview::STATUS_HIDDEN,
        ])->save();

        $team = $review->team;

        if ($team !== null) {
            $this->teams->recalculateRating($team);
        }

        return $review->refresh();
    }

    /**
     * @return Collection<int, JobTeamEarning>
     */
    public function earnings(User $viewer, ?JobTeam $team = null, int $limit = 50): Collection
    {
        $query = JobTeamEarning::query()
            ->with(['team', 'engagement', 'invoice', 'transaction'])
            ->orderByDesc('id')
            ->limit(max(1, min(100, $limit)));

        if ($team !== null) {
            $this->assertActiveMember($team, $viewer);
            $query->where('team_id', $team->id);
        } else {
            $query->where('user_id', $viewer->id);
        }

        return $query->get();
    }

    /**
     * Crew dashboard for members: money, work and review signals.
     *
     * @return array<string, mixed>
     */
    public function dashboard(JobTeam $team, User $viewer): array
    {
        $this->assertActiveMember($team, $viewer);

        $open = JobTeamEngagement::query()
            ->where('team_id', $team->id)
            ->whereIn('status', [
                JobTeamEngagement::STATUS_APPLIED,
                JobTeamEngagement::STATUS_ACCEPTED,
                JobTeamEngagement::STATUS_IN_PROGRESS,
            ])
            ->count();

        $earnings = JobTeamEarning::query()
            ->where('team_id', $team->id)
            ->where('status', JobTeamEarning::STATUS_PAID)
            ->selectRaw('count(*) as rows, sum(amount) as total')
            ->first();

        $myEarnings = (int) JobTeamEarning::query()
            ->where('team_id', $team->id)
            ->where('user_id', $viewer->id)
            ->where('status', JobTeamEarning::STATUS_PAID)
            ->sum('amount');

        return [
            'open_engagements' => $open,
            'completed_engagements' => (int) $team->completed_engagements,
            'paid_rows' => (int) ($earnings->rows ?? 0),
            'total_earnings' => (int) $team->total_earnings,
            'my_earnings' => $myEarnings,
            'rating' => (float) $team->rating_avg,
            'reviews_count' => (int) $team->reviews_count,
        ];
    }

    public function engagementForApplication(JobApplication $application): ?JobTeamEngagement
    {
        if ($application->team_id === null) {
            return null;
        }

        return JobTeamEngagement::query()
            ->where('team_id', $application->team_id)
            ->where('job_posting_id', $application->job_posting_id)
            ->latest('id')
            ->first();
    }

    public function engagementForRequest(HireServiceRequest $request): ?JobTeamEngagement
    {
        if ($request->team_id === null) {
            return null;
        }

        return JobTeamEngagement::query()
            ->where('team_id', $request->team_id)
            ->where('hire_request_id', $request->id)
            ->latest('id')
            ->first();
    }

    private function invoiceFor(JobTeamEngagement $engagement): ?HireInvoice
    {
        if ($engagement->hire_request_id === null) {
            return null;
        }

        return HireInvoice::query()
            ->where('service_request_id', $engagement->hire_request_id)
            ->where('status', HireInvoice::STATUS_PAID)
            ->latest('id')
            ->first();
    }

    private function isEmployer(User $actor, JobTeamEngagement $engagement): bool
    {
        if ($engagement->kind === JobTeamEngagement::KIND_JOB) {
            $job = $engagement->job()->first();

            return $job !== null && $job->isOwnedBy($actor);
        }

        $request = $engagement->hireRequest()->first();

        return $request !== null && $request->isOwnedBy($actor);
    }

    private function optionalRating(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return max(1, min(5, (int) $value));
    }

    private function assertCrewCanWork(JobTeam $team): void
    {
        if ($team->isSuspended()) {
            throw ValidationException::withMessages([
                'team' => ['This crew is suspended and cannot take new work.'],
            ]);
        }

        if (! $team->is_active) {
            throw ValidationException::withMessages([
                'team' => ['This crew is inactive.'],
            ]);
        }
    }

    private function assertActiveMember(JobTeam $team, User $actor): void
    {
        $isMember = $team->activeMembers()->where('user_id', $actor->id)->exists();

        if (! $isMember) {
            abort(403, 'You are not an active member of this crew.');
        }
    }

    private function teamHasMember(JobTeam $team, int $userId): bool
    {
        return $team->activeMembers()->where('user_id', $userId)->exists();
    }

    /**
     * @return list<int>
     */
    private function activeMemberIds(JobTeam $team): array
    {
        return $team->activeMembers()->pluck('user_id')->map(fn ($id) => (int) $id)->all();
    }
}
