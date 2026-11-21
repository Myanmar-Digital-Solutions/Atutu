<?php

namespace App\Modules\Donations\Services;

use App\Modules\Donations\Models\Donation;
use App\Modules\Donations\Models\DonationCampaign;
use App\Modules\Donations\Models\DonationRecurringPlan;
use App\Modules\Memberships\Models\LoyaltyTransaction;
use App\Modules\Memberships\Services\LoyaltyService;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use App\Modules\Wallet\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DonationService
{
    public function __construct(
        private readonly WalletService $wallets,
        private readonly LoyaltyService $loyalty,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * @param  array{amount: int, message?: ?string, anonymous?: bool}  $data
     */
    public function donate(
        User $user,
        DonationCampaign $campaign,
        array $data,
        ?DonationRecurringPlan $plan = null,
    ): Donation {
        $amount = (int) $data['amount'];
        $message = isset($data['message']) && trim((string) $data['message']) !== ''
            ? trim((string) $data['message'])
            : null;
        $anonymous = (bool) ($data['anonymous'] ?? false);

        $this->assertAmount($amount, $plan !== null);
        $this->assertCurrency($campaign);

        $donation = DB::transaction(function () use (
            $user,
            $campaign,
            $amount,
            $message,
            $anonymous,
            $plan,
        ): Donation {
            /** @var DonationCampaign $locked */
            $locked = DonationCampaign::query()
                ->whereKey($campaign->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $locked->isOpen()) {
                throw ValidationException::withMessages([
                    'donation_campaign_id' => ['This campaign is closed and no longer accepts donations.'],
                ]);
            }

            /** @var Donation $donation */
            $donation = Donation::query()->create([
                'reference' => $this->nextReference(),
                'donation_campaign_id' => $locked->id,
                'user_id' => $user->id,
                'recurring_plan_id' => $plan?->id,
                'amount' => $amount,
                'currency' => (string) $locked->currency,
                'message' => $message,
                'anonymous' => $anonymous,
                'status' => Donation::STATUS_COMPLETED,
            ]);

            $this->wallets->debit(
                $user,
                $amount,
                WalletTransaction::REASON_DONATION,
                $donation,
                'Donation: '.$locked->title,
                [
                    'campaign_id' => $locked->id,
                    'reference' => $donation->reference,
                ],
            );

            $this->loyalty->awardSpend(
                $user,
                $amount,
                LoyaltyTransaction::SOURCE_DONATION,
                (int) $donation->id,
                'Donation: '.$locked->title,
            );

            return $donation;
        });

        $donation->load('campaign');

        $this->notifyDonor($donation);
        $this->syncMilestones($campaign->refresh());

        return $donation;
    }

    public function refund(Donation $donation, User $admin, ?string $reason = null): Donation
    {
        $refunded = DB::transaction(function () use ($donation, $admin, $reason): Donation {
            /** @var Donation $locked */
            $locked = Donation::query()
                ->whereKey($donation->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === Donation::STATUS_REFUNDED) {
                throw ValidationException::withMessages([
                    'donation' => ['This donation has already been refunded.'],
                ]);
            }

            if ($locked->status !== Donation::STATUS_COMPLETED) {
                throw ValidationException::withMessages([
                    'donation' => ['Only completed donations can be refunded.'],
                ]);
            }

            $locked->loadMissing(['user', 'campaign']);

            $this->wallets->credit(
                $locked->user,
                (int) $locked->amount,
                WalletTransaction::REASON_DONATION_REFUND,
                $locked,
                'Refund: '.($locked->campaign?->title ?? 'donation'),
                [
                    'campaign_id' => $locked->donation_campaign_id,
                    'reference' => $locked->reference,
                ],
            );

            $this->loyalty->reverseSpend(
                $locked->user,
                LoyaltyTransaction::SOURCE_DONATION,
                (int) $locked->id,
                'Donation refunded: '.$locked->reference,
            );

            $locked->forceFill([
                'status' => Donation::STATUS_REFUNDED,
                'refunded_at' => now(),
                'refunded_by' => $admin->id,
                'refund_reason' => $reason !== null && trim($reason) !== '' ? trim($reason) : null,
            ])->save();

            return $locked;
        });

        $refunded->load(['campaign', 'user', 'refundedBy']);

        $this->notifications->notify(
            $refunded->user_id,
            'donation.refunded',
            'Donation refunded',
            Money::format((int) $refunded->amount, $refunded->currency)
                .' was returned to your wallet for "'
                .($refunded->campaign?->title ?? 'your donation').'".',
            [
                'campaign_id' => $refunded->donation_campaign_id,
                'donation_id' => $refunded->id,
                'status' => Donation::STATUS_REFUNDED,
            ],
        );

        return $refunded;
    }

    public function syncMilestones(DonationCampaign $campaign): void
    {
        $goal = (int) $campaign->goal_amount;

        if ($goal <= 0) {
            return;
        }

        $raised = (int) $campaign->donations()
            ->where('status', Donation::STATUS_COMPLETED)
            ->sum('amount');

        $goalReached = $raised >= $goal;
        $halfway = $raised * 2 >= $goal;

        if ($goalReached && $campaign->goal_reached_at === null) {
            $claimed = DonationCampaign::query()
                ->whereKey($campaign->id)
                ->whereNull('goal_reached_at')
                ->update([
                    'goal_reached_at' => now(),
                    'halfway_notified_at' => $campaign->halfway_notified_at ?? now(),
                ]);

            if ($claimed === 1) {
                $this->notifyMilestone($campaign, $raised, 100);
            }

            return;
        }

        if (! $goalReached && $halfway && $campaign->halfway_notified_at === null) {
            $claimed = DonationCampaign::query()
                ->whereKey($campaign->id)
                ->whereNull('halfway_notified_at')
                ->update(['halfway_notified_at' => now()]);

            if ($claimed === 1) {
                $this->notifyMilestone($campaign, $raised, 50);
            }
        }
    }

    public function nextReference(): string
    {
        $prefix = strtoupper((string) config('atutu.donations.receipt_prefix', 'DON'));

        return $prefix.'-'.now()->format('Ymd').'-'.strtoupper(substr((string) Str::ulid(), -8));
    }

    private function assertAmount(int $amount, bool $recurring): void
    {
        $min = (int) config(
            $recurring ? 'atutu.donations.recurring.min_amount' : 'atutu.donations.min_amount',
            500,
        );
        $max = (int) config(
            $recurring ? 'atutu.donations.recurring.max_amount' : 'atutu.donations.max_amount',
            5000000,
        );

        if ($amount < max(1, $min) || $amount > max($min, $max)) {
            throw ValidationException::withMessages([
                'amount' => ['The donation amount must be between '
                    .number_format(max(1, $min)).' and '.number_format(max($min, $max)).'.'],
            ]);
        }
    }

    private function assertCurrency(DonationCampaign $campaign): void
    {
        $campaignCurrency = strtoupper((string) $campaign->currency);
        $walletCurrency = strtoupper((string) config('atutu.wallet.currency', 'ATT'));

        /*
         * A Kyat campaign is paid from an ATT wallet: the platform quotes prices
         * in the market currency and holds them in ATT at one for one. Only a
         * genuinely foreign campaign is refused.
         */
        if ($campaignCurrency !== '' && ! Money::interchangeable($campaignCurrency, $walletCurrency)) {
            throw ValidationException::withMessages([
                'donation_campaign_id' => ['This campaign accepts '.Money::label($campaignCurrency)
                    .', but your wallet is in '.Money::label($walletCurrency).'.'],
            ]);
        }
    }

    private function notifyDonor(Donation $donation): void
    {
        if (! config('atutu.donations.thank_you_notifications', true)) {
            return;
        }

        $title = $donation->campaign?->title ?? 'this campaign';

        $this->notifications->notify(
            $donation->user_id,
            'donation.received',
            'Thank you for donating',
            Money::format((int) $donation->amount, $donation->currency)
                .' went to "'.$title.'". Receipt '.$donation->reference.'.',
            [
                'campaign_id' => $donation->donation_campaign_id,
                'donation_id' => $donation->id,
                'status' => Donation::STATUS_COMPLETED,
            ],
        );
    }

    private function notifyMilestone(DonationCampaign $campaign, int $raised, int $percent): void
    {
        if (! config('atutu.donations.milestone_notifications', true)) {
            return;
        }

        $donorIds = $campaign->donations()
            ->where('status', Donation::STATUS_COMPLETED)
            ->distinct()
            ->pluck('user_id');

        if ($donorIds->isEmpty()) {
            return;
        }

        $goal = (int) $campaign->goal_amount;

        $this->notifications->notifyMany(
            $donorIds,
            $percent >= 100 ? 'donation.goal_reached' : 'donation.milestone',
            $percent >= 100 ? 'Goal reached: '.$campaign->title : 'Halfway there: '.$campaign->title,
            Money::format($raised, $campaign->currency).' of '.Money::format($goal, $campaign->currency)
                .' raised ('.$percent.'%).',
            [
                'campaign_id' => $campaign->id,
                'goal_percent' => $percent,
                'raised_amount' => $raised,
                'goal_amount' => $goal,
            ],
        );
    }
}
