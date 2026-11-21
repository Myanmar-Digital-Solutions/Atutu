<?php

namespace App\Modules\Jobs\Services;

use App\Modules\Jobs\Models\JobApplication;
use App\Modules\Jobs\Models\JobPosting;
use App\Modules\Jobs\Models\JobShare;
use App\Modules\Jobs\Models\JobShareReward;
use App\Modules\Jobs\Models\JobTeam;
use App\Modules\Jobs\Models\JobTeamMember;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use App\Modules\Wallet\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class JobReferralService
{
    public function __construct(
        private readonly WalletService $wallets,
        private readonly NotificationService $notifications,
    ) {}

    public function enabled(): bool
    {
        return (bool) config('atutu.jobs.referral.enabled', true);
    }

    public function rewardAmount(): int
    {
        return max(0, (int) config('atutu.jobs.referral.reward_amount', 5000));
    }

    public function monthlyCap(): int
    {
        return max(0, (int) config('atutu.jobs.referral.monthly_cap', 50000));
    }

    public function teamApplicantBps(): int
    {
        return min(10000, max(0, (int) config('atutu.jobs.referral.team_applicant_bps', 4000)));
    }

    public function currency(): string
    {
        return (string) config('atutu.jobs.currency', 'MMK');
    }

    /**
     * @param  array{team_id?: int|null, channel?: string|null, note?: string|null}  $attributes
     */
    public function share(User $sharer, JobPosting $job, array $attributes): JobShare
    {
        if (! $job->isOpen()) {
            throw ValidationException::withMessages([
                'job' => ['Only open job postings can be shared.'],
            ]);
        }

        $teamId = $attributes['team_id'] ?? null;

        if ($teamId !== null) {
            $team = JobTeam::query()->find($teamId);

            if ($team === null || ! $team->isActive()) {
                throw ValidationException::withMessages([
                    'team_id' => ['Choose an active team you belong to.'],
                ]);
            }

            if (! $team->hasActiveMember($sharer)) {
                throw ValidationException::withMessages([
                    'team_id' => ['You can only share to a team you belong to.'],
                ]);
            }
        }

        $note = isset($attributes['note']) ? trim((string) $attributes['note']) : null;

        return JobShare::query()->create([
            'job_posting_id' => $job->id,
            'user_id' => $sharer->id,
            'team_id' => $teamId,
            'channel' => $attributes['channel']
                ?? ($teamId !== null ? JobShare::CHANNEL_TEAM : JobShare::CHANNEL_LINK),
            'note' => $note === '' ? null : $note,
        ]);
    }

    public function findByToken(string $token): JobShare
    {
        $share = JobShare::query()->where('uuid', $token)->first();

        if ($share === null) {
            throw ValidationException::withMessages([
                'share_token' => ['This share link is invalid or no longer available.'],
            ]);
        }

        return $share;
    }

    public function recordClick(JobShare $share): JobShare
    {
        $share->increment('clicks_count');

        return $share->refresh();
    }

    public function claim(JobPosting $job, User $applicant, ?string $token): ?JobShare
    {
        $token = $token === null ? '' : trim($token);

        if ($token === '') {
            return null;
        }

        $share = $this->findByToken($token);

        if ($share->job_posting_id !== $job->id) {
            throw ValidationException::withMessages([
                'share_token' => ['This share link belongs to a different job.'],
            ]);
        }

        if ($share->user_id === $applicant->id) {
            throw ValidationException::withMessages([
                'share_token' => ['You cannot apply through your own share link.'],
            ]);
        }

        return $share;
    }

    public function recordApplication(JobShare $share, JobApplication $application): void
    {
        $share->increment('applications_count');

        $job = $application->job;

        if ($job === null
            || $share->user_id === $application->user_id
            || $share->user_id === $job->user_id) {
            return;
        }

        $this->notifications->notify(
            $share->user_id,
            'job.share_application',
            'Someone applied through your share',
            $application->user?->displayName().' applied for '.$job->title.'.',
            [
                'job_posting_id' => $job->id,
                'job_application_id' => $application->id,
                'job_share_id' => $share->id,
            ],
        );
    }

    /**
     * Pay the referral reward when an application is marked hired.
     *
     * @return list<JobShareReward>
     */
    public function rewardForHire(JobApplication $application): array
    {
        $application->loadMissing(['job', 'user']);

        if ($application->status !== JobApplication::STATUS_HIRED) {
            return [];
        }

        $share = JobShare::query()->find($application->job_share_id);
        $job = $application->job;

        if ($share === null || $job === null || ! $this->enabled()) {
            return [];
        }

        if ($share->job_posting_id !== $job->id
            || $share->user_id === $application->user_id
            || $job->user_id === $share->user_id) {
            return [];
        }

        $base = $this->rewardAmount();

        if ($base <= 0) {
            return [];
        }

        [$sharerAmount, $applicantAmount] = $this->split($share, $application, $base);

        [$paid, $capped, $fresh] = DB::transaction(function () use (
            $share,
            $application,
            $job,
            $sharerAmount,
            $applicantAmount,
        ): array {
            $locked = JobShare::query()->whereKey($share->id)->lockForUpdate()->first();

            $existing = JobShareReward::query()
                ->where('job_application_id', $application->id)
                ->get()
                ->all();

            if ($existing !== []) {
                return [$existing, [], false];
            }

            $payouts = [];

            if ($sharerAmount > 0) {
                $payouts[] = [
                    'user' => $share->user,
                    'role' => JobShareReward::ROLE_SHARER,
                    'amount' => $sharerAmount,
                    'description' => 'Referral reward for '.$job->title,
                ];
            }

            if ($applicantAmount > 0 && $application->user !== null) {
                $payouts[] = [
                    'user' => $application->user,
                    'role' => JobShareReward::ROLE_TEAM_MEMBER,
                    'amount' => $applicantAmount,
                    'description' => 'Team bonus for '.$job->title,
                ];
            }

            $paid = [];
            $capped = [];

            foreach ($payouts as $payout) {
                $user = $payout['user'];
                $cap = $this->monthlyCap();

                if ($cap > 0 && $this->paidThisMonth($user) + $payout['amount'] > $cap) {
                    $capped[] = ['user' => $user, 'amount' => $payout['amount']];

                    continue;
                }

                $reward = JobShareReward::query()->create([
                    'job_share_id' => $locked->id,
                    'job_application_id' => $application->id,
                    'user_id' => $user->id,
                    'role' => $payout['role'],
                    'amount' => $payout['amount'],
                    'currency' => $this->currency(),
                    'status' => JobShareReward::STATUS_PAID,
                    'paid_at' => now(),
                ]);

                $transaction = $this->wallets->credit(
                    $user,
                    $payout['amount'],
                    WalletTransaction::REASON_JOB_REFERRAL_REWARD,
                    $reward,
                    $payout['description'],
                    [
                        'job_posting_id' => $job->id,
                        'job_application_id' => $application->id,
                        'job_share_id' => $locked->id,
                        'role' => $payout['role'],
                    ],
                );

                $reward->forceFill(['wallet_transaction_id' => $transaction->id])->save();
                $paid[] = $reward;
            }

            if ($paid !== []) {
                $locked->increment('hires_count');
            }

            return [$paid, $capped, true];
        });

        if (! $fresh) {
            return $paid;
        }

        foreach ($paid as $reward) {
            $this->notifications->notify(
                $reward->user_id,
                'job.referral_reward',
                'Referral reward received',
                Money::format($reward->amount, $reward->currency).' for '.$job->title.' is in your wallet.',
                [
                    'job_posting_id' => $job->id,
                    'job_application_id' => $application->id,
                    'job_share_id' => $reward->job_share_id,
                    'reward_id' => $reward->id,
                    'amount' => $reward->amount,
                    'currency' => $reward->currency,
                ],
            );
        }

        foreach ($capped as $entry) {
            $this->notifications->notify(
                $entry['user']->id,
                'job.referral_reward_capped',
                'Monthly referral cap reached',
                'The monthly referral reward limit is reached, so '.Money::format($entry['amount'], $this->currency()).' was not paid.',
                [
                    'job_posting_id' => $job->id,
                    'job_application_id' => $application->id,
                    'amount' => $entry['amount'],
                ],
            );
        }

        return $paid;
    }

    /**
     * @return array{0: int, 1: int} sharer amount, hired team member amount
     */
    private function split(JobShare $share, JobApplication $application, int $base): array
    {
        if ($share->team_id === null) {
            return [$base, 0];
        }

        $isTeamMember = JobTeamMember::query()
            ->where('team_id', $share->team_id)
            ->where('user_id', $application->user_id)
            ->where('status', JobTeam::STATUS_ACTIVE)
            ->exists();

        if (! $isTeamMember) {
            return [$base, 0];
        }

        $applicant = intdiv($base * $this->teamApplicantBps(), 10000);

        return [$base - $applicant, $applicant];
    }

    private function paidThisMonth(User $user): int
    {
        return (int) JobShareReward::query()
            ->where('user_id', $user->id)
            ->where('status', JobShareReward::STATUS_PAID)
            ->where('paid_at', '>=', now()->startOfMonth())
            ->sum('amount');
    }
}
