<?php

namespace App\Modules\Donations\Services;

use App\Modules\Donations\Models\DonationCampaign;
use App\Modules\Donations\Models\DonationRecurringPlan;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Users\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class DonationRecurringService
{
    public function __construct(
        private readonly DonationService $donations,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * @param  array{amount: int, frequency?: string, message?: ?string, anonymous?: bool}  $data
     */
    public function create(User $user, DonationCampaign $campaign, array $data): DonationRecurringPlan
    {
        if (! config('atutu.donations.recurring.enabled', true)) {
            throw ValidationException::withMessages([
                'recurring' => ['Recurring donations are not available right now.'],
            ]);
        }

        if (! $campaign->isOpen()) {
            throw ValidationException::withMessages([
                'donation_campaign_id' => ['This campaign is closed and no longer accepts donations.'],
            ]);
        }

        $frequency = (string) ($data['frequency'] ?? DonationRecurringPlan::FREQUENCY_MONTHLY);
        $this->assertFrequency($frequency);
        $this->assertAmount((int) $data['amount']);

        $active = DonationRecurringPlan::query()
            ->where('user_id', $user->id)
            ->where('status', DonationRecurringPlan::STATUS_ACTIVE)
            ->count();

        $limit = max(1, (int) config('atutu.donations.recurring.max_active_plans', 5));

        if ($active >= $limit) {
            throw ValidationException::withMessages([
                'recurring' => ['You already have '.$limit.' active recurring donations.'],
            ]);
        }

        return DonationRecurringPlan::query()->create([
            'user_id' => $user->id,
            'donation_campaign_id' => $campaign->id,
            'amount' => (int) $data['amount'],
            'currency' => (string) $campaign->currency,
            'frequency' => $frequency,
            'status' => DonationRecurringPlan::STATUS_ACTIVE,
            'anonymous' => (bool) ($data['anonymous'] ?? false),
            'message' => isset($data['message']) && trim((string) $data['message']) !== ''
                ? trim((string) $data['message'])
                : null,
            'next_run_at' => $this->nextFrom(now(), $frequency),
        ]);
    }

    /**
     * @param  array{amount?: int, message?: ?string, anonymous?: bool}  $data
     */
    public function update(DonationRecurringPlan $plan, array $data): DonationRecurringPlan
    {
        if ($plan->status === DonationRecurringPlan::STATUS_CANCELLED) {
            throw ValidationException::withMessages([
                'plan' => ['This recurring donation was cancelled.'],
            ]);
        }

        if (array_key_exists('amount', $data)) {
            $this->assertAmount((int) $data['amount']);
            $plan->amount = (int) $data['amount'];
        }

        if (array_key_exists('message', $data)) {
            $message = trim((string) ($data['message'] ?? ''));
            $plan->message = $message !== '' ? $message : null;
        }

        if (array_key_exists('anonymous', $data)) {
            $plan->anonymous = (bool) $data['anonymous'];
        }

        $plan->save();

        return $plan;
    }

    public function pause(DonationRecurringPlan $plan): DonationRecurringPlan
    {
        if ($plan->status === DonationRecurringPlan::STATUS_CANCELLED) {
            throw ValidationException::withMessages([
                'plan' => ['This recurring donation was cancelled.'],
            ]);
        }

        if ($plan->status !== DonationRecurringPlan::STATUS_PAUSED) {
            $plan->forceFill([
                'status' => DonationRecurringPlan::STATUS_PAUSED,
                'paused_at' => now(),
            ])->save();
        }

        return $plan;
    }

    public function resume(DonationRecurringPlan $plan): DonationRecurringPlan
    {
        if ($plan->status === DonationRecurringPlan::STATUS_CANCELLED) {
            throw ValidationException::withMessages([
                'plan' => ['This recurring donation was cancelled.'],
            ]);
        }

        $campaign = $plan->campaign()->first();

        if ($campaign === null || ! $campaign->isOpen()) {
            throw ValidationException::withMessages([
                'campaign' => ['This campaign is no longer accepting donations.'],
            ]);
        }

        if ($plan->status !== DonationRecurringPlan::STATUS_ACTIVE) {
            $plan->forceFill([
                'status' => DonationRecurringPlan::STATUS_ACTIVE,
                'paused_at' => null,
                'failures' => 0,
                'next_run_at' => $this->nextFrom(now(), $plan->frequency),
            ])->save();
        }

        return $plan;
    }

    public function cancel(DonationRecurringPlan $plan): DonationRecurringPlan
    {
        if ($plan->status !== DonationRecurringPlan::STATUS_CANCELLED) {
            $plan->forceFill([
                'status' => DonationRecurringPlan::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'paused_at' => null,
            ])->save();
        }

        return $plan;
    }

    /**
     * @return array{processed: int, donated: int, failed: int, paused: int}
     */
    public function processDue(?int $limit = null): array
    {
        $limit = $limit ?? (int) config('atutu.donations.recurring.batch', 200);

        $plans = DonationRecurringPlan::query()
            ->with(['campaign', 'user'])
            ->due()
            ->orderBy('next_run_at')
            ->limit(max(1, $limit))
            ->get();

        $result = ['processed' => 0, 'donated' => 0, 'failed' => 0, 'paused' => 0];

        foreach ($plans as $plan) {
            // Claim the run atomically (advance next_run_at under a row lock)
            // so overlapping scheduler runs cannot donate twice for one cycle.
            $claimed = DB::transaction(function () use ($plan): ?DonationRecurringPlan {
                $locked = DonationRecurringPlan::query()
                    ->whereKey($plan->id)
                    ->lockForUpdate()
                    ->first();

                if ($locked === null
                    || $locked->status !== DonationRecurringPlan::STATUS_ACTIVE
                    || $locked->next_run_at === null
                    || $locked->next_run_at->isFuture()) {
                    return null;
                }

                $locked->forceFill([
                    'last_run_at' => now(),
                    'next_run_at' => $this->advance($locked, $locked->next_run_at),
                ])->save();

                return $locked;
            });

            if ($claimed === null) {
                continue;
            }

            $plan = $claimed->load(['campaign', 'user']);
            $result['processed']++;

            $campaign = $plan->campaign;

            if ($plan->user === null || $campaign === null) {
                $this->cancel($plan);
                continue;
            }

            if (! $campaign->isOpen()) {
                $this->pauseForClosedCampaign($plan, $campaign);
                $result['paused']++;

                continue;
            }

            try {
                $donation = $this->donations->donate(
                    $plan->user,
                    $campaign,
                    [
                        'amount' => (int) $plan->amount,
                        'message' => $plan->message,
                        'anonymous' => (bool) $plan->anonymous,
                    ],
                    $plan,
                );
            } catch (ValidationException $exception) {
                $this->handleFailure($plan, $exception->getMessage());
                $result['failed']++;

                if ($plan->status === DonationRecurringPlan::STATUS_PAUSED) {
                    $result['paused']++;
                }

                continue;
            } catch (Throwable $exception) {
                Log::warning('Recurring donation failed.', [
                    'plan_id' => $plan->id,
                    'error' => $exception->getMessage(),
                ]);

                $this->handleFailure($plan, 'An unexpected error interrupted the payment.');
                $result['failed']++;

                if ($plan->status === DonationRecurringPlan::STATUS_PAUSED) {
                    $result['paused']++;
                }

                continue;
            }

            $plan->forceFill([
                'failures' => 0,
                'last_donation_id' => $donation->id,
            ])->save();

            $result['donated']++;
        }

        return $result;
    }

    private function pauseForClosedCampaign(DonationRecurringPlan $plan, DonationCampaign $campaign): void
    {
        $this->pause($plan);

        $this->notifications->notify(
            $plan->user_id,
            'donation.recurring_paused',
            'Recurring donation paused',
            'Your recurring donation to "'.$campaign->title
                .'" was paused because the campaign stopped accepting donations.',
            [
                'plan_id' => $plan->id,
                'campaign_id' => $campaign->id,
                'status' => DonationRecurringPlan::STATUS_PAUSED,
            ],
        );
    }

    private function handleFailure(DonationRecurringPlan $plan, ?string $reason): void
    {
        $maxFailures = max(1, (int) config('atutu.donations.recurring.max_failures', 3));
        $failures = (int) $plan->failures + 1;

        if ($failures >= $maxFailures) {
            $plan->forceFill([
                'failures' => $failures,
                'status' => DonationRecurringPlan::STATUS_PAUSED,
                'paused_at' => now(),
            ])->save();

            $this->notifications->notify(
                $plan->user_id,
                'donation.recurring_paused',
                'Recurring donation paused',
                'We paused your recurring donation after '.$failures
                    .' failed attempts. Top up your wallet, then resume the plan.',
                [
                    'plan_id' => $plan->id,
                    'campaign_id' => $plan->donation_campaign_id,
                    'status' => DonationRecurringPlan::STATUS_PAUSED,
                ],
            );

            return;
        }

        $plan->forceFill([
            'failures' => $failures,
        ])->save();

        $this->notifications->notify(
            $plan->user_id,
            'donation.recurring_failed',
            'Recurring donation failed',
            ($reason !== null ? $reason.' ' : '')
                .'We will try again on '
                .$plan->next_run_at?->format('M j, Y').'.',
            [
                'plan_id' => $plan->id,
                'campaign_id' => $plan->donation_campaign_id,
                'status' => $plan->status,
            ],
        );
    }

    private function advance(DonationRecurringPlan $plan, Carbon $base): Carbon
    {
        $next = $plan->nextRunAfter($base);
        $guard = 0;

        while ($next->isPast() && $guard < 60) {
            $next = $plan->nextRunAfter($next);
            $guard++;
        }

        return $next;
    }

    private function nextFrom(Carbon $base, string $frequency): Carbon
    {
        return $frequency === DonationRecurringPlan::FREQUENCY_WEEKLY
            ? $base->copy()->addWeek()
            : $base->copy()->addMonthNoOverflow();
    }

    private function assertFrequency(string $frequency): void
    {
        $allowed = (array) config('atutu.donations.recurring.frequencies', DonationRecurringPlan::FREQUENCIES);

        if (! in_array($frequency, $allowed, true)) {
            throw ValidationException::withMessages([
                'frequency' => ['Choose one of: '.implode(', ', $allowed).'.'],
            ]);
        }
    }

    private function assertAmount(int $amount): void
    {
        $min = max(1, (int) config('atutu.donations.recurring.min_amount', 500));
        $max = max($min, (int) config('atutu.donations.recurring.max_amount', 5000000));

        if ($amount < $min || $amount > $max) {
            throw ValidationException::withMessages([
                'amount' => ['The recurring amount must be between '
                    .number_format($min).' and '.number_format($max).'.'],
            ]);
        }
    }
}
