<?php

namespace App\Modules\PointBid\Services;

use App\Modules\Marketplace\Models\MarketplaceListing;
use App\Modules\Memberships\Models\LoyaltyTransaction;
use App\Modules\Memberships\Services\LoyaltyService;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\PointBid\Models\PointBidPrediction;
use App\Modules\PointBid\Models\PointBidPredictionOption;
use App\Modules\PointBid\Models\PointBidPredictionStake;
use App\Modules\PointBid\Models\PointBidPrivateTransaction;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PredictionService
{
    public function __construct(
        private readonly LoyaltyService $loyalty,
        private readonly NotificationService $notifications,
        private readonly PointBidAuditService $audit,
        private readonly GamificationService $gamification,
    ) {}

    public function allowedTypes(): array
    {
        return array_values(array_filter(
            (array) config('atutu.pointbid.prediction_types', PointBidPrediction::TYPES),
            fn ($type) => in_array($type, PointBidPrediction::TYPES, true),
        ));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(User $seller, MarketplaceListing $listing, array $attributes): PointBidPrediction
    {
        if (! $listing->isPrivate()) {
            throw ValidationException::withMessages([
                'listing' => ['Predictions are only available on private-mode listings.'],
            ]);
        }

        if (! $listing->isOwnedBy($seller)) {
            abort(403);
        }

        if ($listing->status === MarketplaceListing::STATUS_SOLD || $listing->isExpired()) {
            throw ValidationException::withMessages([
                'listing' => ['This listing is no longer open for predictions.'],
            ]);
        }

        $type = (string) ($attributes['type'] ?? '');

        if (! in_array($type, $this->allowedTypes(), true)) {
            throw ValidationException::withMessages([
                'type' => ['Private-mode predictions support range, binary and sold/not-sold only.'],
            ]);
        }

        $alreadyOpen = PointBidPrediction::query()
            ->where('marketplace_listing_id', $listing->id)
            ->where('type', $type)
            ->whereIn('status', [PointBidPrediction::STATUS_OPEN, PointBidPrediction::STATUS_CLOSED])
            ->exists();

        if ($alreadyOpen) {
            throw ValidationException::withMessages([
                'type' => ['An unsettled prediction of this type already exists for the listing.'],
            ]);
        }

        $closesAt = $this->closesAt($listing, $attributes['closes_at'] ?? null);
        $options = $this->buildOptions($type, $attributes);

        return DB::transaction(function () use ($seller, $listing, $type, $attributes, $closesAt, $options): PointBidPrediction {
            $prediction = PointBidPrediction::query()->create([
                'marketplace_listing_id' => $listing->id,
                'created_by' => $seller->id,
                'type' => $type,
                'question' => trim((string) ($attributes['question'] ?? $this->defaultQuestion($type, $attributes))),
                'threshold' => $type === PointBidPrediction::TYPE_BINARY ? (int) $attributes['threshold'] : null,
                'status' => PointBidPrediction::STATUS_OPEN,
                'closes_at' => $closesAt,
                'pool_points' => 0,
                'fee_points' => 0,
                'fee_bps' => $this->feeBps(),
            ]);

            foreach ($options as $position => $option) {
                $prediction->options()->create([
                    'label' => $option['label'],
                    'min_value' => $option['min_value'] ?? null,
                    'max_value' => $option['max_value'] ?? null,
                    'outcome' => $option['outcome'] ?? null,
                    'position' => $position,
                    'is_winning' => false,
                ]);
            }

            $this->audit->log($seller, 'pointbid.prediction_created', $prediction, [
                'marketplace_listing_id' => $listing->id,
                'type' => $type,
            ]);

            return $prediction->refresh()->load(['options', 'listing']);
        });
    }

    public function stake(User $user, PointBidPrediction $prediction, int $optionId, int $points): PointBidPredictionStake
    {
        $minimum = max(1, (int) config('atutu.pointbid.min_stake_points', 1));
        $maximum = max($minimum, (int) config('atutu.pointbid.max_stake_points', 1000000));

        if ($points < $minimum || $points > $maximum) {
            throw ValidationException::withMessages([
                'points' => ['Stake between '.number_format($minimum).' and '.number_format($maximum).' points.'],
            ]);
        }

        $stake = DB::transaction(function () use ($user, $prediction, $optionId, $points): PointBidPredictionStake {
            $locked = PointBidPrediction::query()->lockForUpdate()->find($prediction->id);

            if ($locked === null || ! $locked->isOpen()) {
                throw ValidationException::withMessages([
                    'prediction' => ['This prediction market is closed.'],
                ]);
            }

            $listing = MarketplaceListing::query()->find($locked->marketplace_listing_id);

            if ($listing === null
                || ! $listing->isPrivate()
                || ! in_array($listing->status, [MarketplaceListing::STATUS_ACTIVE, MarketplaceListing::STATUS_RESERVED], true)
                || $listing->isExpired()) {
                throw ValidationException::withMessages([
                    'prediction' => ['The listing is no longer accepting prediction stakes.'],
                ]);
            }

            if (PointBidPredictionStake::query()
                ->where('pointbid_prediction_id', $locked->id)
                ->where('user_id', $user->id)
                ->exists()) {
                throw ValidationException::withMessages([
                    'points' => ['You already placed a stake on this prediction.'],
                ]);
            }

            $option = PointBidPredictionOption::query()
                ->where('pointbid_prediction_id', $locked->id)
                ->whereKey($optionId)
                ->first();

            if ($option === null) {
                throw ValidationException::withMessages([
                    'option_id' => ['Choose an option from this prediction.'],
                ]);
            }

            $stake = PointBidPredictionStake::query()->create([
                'pointbid_prediction_id' => $locked->id,
                'pointbid_prediction_option_id' => $option->id,
                'user_id' => $user->id,
                'points' => $points,
                'weight_bps' => 10000,
                'effective_points' => $points,
                'status' => PointBidPredictionStake::STATUS_ACTIVE,
                'payout_points' => 0,
            ]);

            $this->loyalty->debitWithSource(
                $user,
                $points,
                LoyaltyTransaction::REASON_POINTBID_STAKE,
                LoyaltyTransaction::SOURCE_POINTBID_STAKE,
                (int) $stake->id,
                'PointBid prediction stake #'.$locked->id,
            );

            $locked->forceFill(['pool_points' => (int) $locked->pool_points + $points])->save();

            $this->audit->log($user, 'pointbid.stake_placed', $locked, [
                'stake_id' => $stake->id,
                'option_id' => $option->id,
                'points' => $points,
            ]);

            return $stake;
        });

        return $stake->refresh()->load(['option', 'prediction', 'user']);
    }

    public function close(User $actor, PointBidPrediction $prediction): PointBidPrediction
    {
        if (! $actor->isAdmin() && (int) $prediction->created_by !== (int) $actor->id) {
            abort(403);
        }

        if ($prediction->status !== PointBidPrediction::STATUS_OPEN) {
            throw ValidationException::withMessages([
                'prediction' => ['This prediction is not open.'],
            ]);
        }

        $prediction->forceFill(['status' => PointBidPrediction::STATUS_CLOSED])->save();

        $this->audit->log($actor, 'pointbid.prediction_closed', $prediction);

        return $prediction->refresh()->load(['options', 'listing']);
    }

    /**
     * Settle every open market on the listing against the hidden final price.
     * Only the system reads the exact price here; responses never expose it.
     */
    public function settleForTransaction(PointBidPrivateTransaction $transaction): void
    {
        $price = $transaction->final_price;

        if ($price === null) {
            return;
        }

        $predictions = PointBidPrediction::query()
            ->where('marketplace_listing_id', $transaction->marketplace_listing_id)
            ->whereIn('status', [PointBidPrediction::STATUS_OPEN, PointBidPrediction::STATUS_CLOSED])
            ->get();

        foreach ($predictions as $prediction) {
            $this->settleOne($prediction, $transaction, $price);
        }
    }

    public function voidForListing(MarketplaceListing $listing, string $reason): int
    {
        $predictions = PointBidPrediction::query()
            ->where('marketplace_listing_id', $listing->id)
            ->whereIn('status', [PointBidPrediction::STATUS_OPEN, PointBidPrediction::STATUS_CLOSED])
            ->get();

        $voided = 0;

        foreach ($predictions as $prediction) {
            $this->voidOne($prediction, $reason);
            $voided++;
        }

        return $voided;
    }

    public function hasUnsettledForListing(MarketplaceListing $listing): bool
    {
        return PointBidPrediction::query()
            ->where('marketplace_listing_id', $listing->id)
            ->whereIn('status', [PointBidPrediction::STATUS_OPEN, PointBidPrediction::STATUS_CLOSED])
            ->exists();
    }

    public function closeDue(): int
    {
        return PointBidPrediction::query()
            ->where('status', PointBidPrediction::STATUS_OPEN)
            ->whereNotNull('closes_at')
            ->where('closes_at', '<=', now())
            ->update(['status' => PointBidPrediction::STATUS_CLOSED, 'updated_at' => now()]);
    }

    /**
     * Refund markets that never resolved: listings that sold/expired outside
     * the dual-confirmation flow, and markets left closed past the grace window.
     */
    public function refundStale(): int
    {
        $graceHours = max(1, (int) config('atutu.pointbid.prediction_unsettled_refund_hours', 168));

        $closedCutoff = now()->subHours($graceHours);

        $listingIds = PointBidPrediction::query()
            ->whereIn('status', [PointBidPrediction::STATUS_OPEN, PointBidPrediction::STATUS_CLOSED])
            ->where(function ($query) use ($closedCutoff): void {
                $query->where(function ($query) use ($closedCutoff): void {
                    $query->where('status', PointBidPrediction::STATUS_CLOSED)
                        ->whereNotNull('closes_at')
                        ->where('closes_at', '<=', $closedCutoff);
                })->orWhereHas('listing', fn ($listing) => $listing->whereIn('status', [
                    MarketplaceListing::STATUS_SOLD,
                    MarketplaceListing::STATUS_PAUSED,
                    MarketplaceListing::STATUS_EXPIRED,
                ]));
            })
            ->distinct()
            ->pluck('marketplace_listing_id');

        $refunded = 0;

        foreach ($listingIds as $listingId) {
            $listing = MarketplaceListing::query()->find($listingId);

            if ($listing !== null) {
                $refunded += $this->voidForListing($listing, 'prediction_unresolved');
            }
        }

        return $refunded;
    }

    private function settleOne(PointBidPrediction $prediction, PointBidPrivateTransaction $transaction, int $price): void
    {
        DB::transaction(function () use ($prediction, $transaction, $price): void {
            $locked = PointBidPrediction::query()->lockForUpdate()->find($prediction->id);

            if ($locked === null || $locked->isSettled()) {
                return;
            }

            $options = PointBidPredictionOption::query()
                ->where('pointbid_prediction_id', $locked->id)
                ->orderBy('position')
                ->orderBy('id')
                ->get();

            $winning = $this->winningOption($locked, $options, $price);

            if ($winning === null) {
                $this->refundStakes($locked, 'pointbid.prediction_voided');

                $locked->forceFill([
                    'status' => PointBidPrediction::STATUS_VOIDED,
                    'settled_at' => now(),
                    'hidden_price' => $price,
                    'winning_option_id' => null,
                    'fee_points' => 0,
                ])->save();

                $this->audit->log(null, 'pointbid.prediction_voided_no_bucket', $locked, [
                    'marketplace_listing_id' => $locked->marketplace_listing_id,
                ]);

                return;
            }

            foreach ($options as $option) {
                $option->forceFill(['is_winning' => $option->id === $winning->id])->save();
            }

            $stakes = PointBidPredictionStake::query()
                ->where('pointbid_prediction_id', $locked->id)
                ->where('status', PointBidPredictionStake::STATUS_ACTIVE)
                ->orderBy('user_id')
                ->get();

            $pool = (int) $stakes->sum('points');
            $fee = intdiv($pool * max(0, (int) $locked->fee_bps), 10000);
            $distributable = max(0, $pool - $fee);
            $participantBps = max(0, min(10000, (int) config('atutu.pointbid.participant_weight_bps', 5000)));

            foreach ($stakes as $stake) {
                $isParticipant = in_array((int) $stake->user_id, [(int) $transaction->seller_id, (int) $transaction->buyer_id], true);
                $weight = $isParticipant ? $participantBps : 10000;
                $effective = max(1, intdiv((int) $stake->points * $weight, 10000));

                $stake->forceFill([
                    'weight_bps' => $weight,
                    'effective_points' => $effective,
                ])->save();
            }

            $winners = $stakes->where('pointbid_prediction_option_id', $winning->id);
            $winnerWeight = (int) $winners->sum('effective_points');

            $notifications = [];
            $paidOut = 0;

            if ($winners->isEmpty()) {
                $this->refundStakes($locked, 'pointbid.prediction_voided');

                $locked->forceFill([
                    'status' => PointBidPrediction::STATUS_VOIDED,
                    'settled_at' => now(),
                    'hidden_price' => $price,
                    'winning_option_id' => $winning->id,
                    'pool_points' => $pool,
                    'fee_points' => 0,
                ])->save();

                $this->audit->log(null, 'pointbid.prediction_refunded_no_winner', $locked, [
                    'marketplace_listing_id' => $locked->marketplace_listing_id,
                ]);

                return;
            }

            foreach ($stakes as $stake) {
                if ($stake->pointbid_prediction_option_id === $winning->id) {
                    $payout = $winnerWeight > 0
                        ? intdiv($distributable * (int) $stake->effective_points, $winnerWeight)
                        : 0;

                    if ($payout > 0) {
                        $this->loyalty->creditWithSource(
                            $stake->user,
                            $payout,
                            LoyaltyTransaction::REASON_POINTBID_PAYOUT,
                            LoyaltyTransaction::SOURCE_POINTBID_PAYOUT,
                            (int) $stake->id,
                            'PointBid prediction payout #'.$locked->id,
                        );

                        $paidOut += $payout;
                    }

                    $stake->forceFill([
                        'status' => PointBidPredictionStake::STATUS_WON,
                        'payout_points' => $payout,
                        'settled_at' => now(),
                    ])->save();

                    $this->gamification->recordPrediction($stake->user, $locked, true);

                    $notifications[] = [
                        'user_id' => $stake->user_id,
                        'won' => true,
                        'payout' => $payout,
                    ];
                } else {
                    $stake->forceFill([
                        'status' => PointBidPredictionStake::STATUS_LOST,
                        'payout_points' => 0,
                        'settled_at' => now(),
                    ])->save();

                    $this->gamification->recordPrediction($stake->user, $locked, false);

                    $notifications[] = [
                        'user_id' => $stake->user_id,
                        'won' => false,
                        'payout' => 0,
                    ];
                }
            }

            $locked->forceFill([
                'status' => PointBidPrediction::STATUS_SETTLED,
                'settled_at' => now(),
                'hidden_price' => $price,
                'winning_option_id' => $winning->id,
                'pool_points' => $pool,
                // Integer division leaves dust behind; book it as fee so the
                // pool always reconciles: pool = payouts + fee.
                'fee_points' => max(0, $pool - $paidOut),
            ])->save();

            $this->audit->log(null, 'pointbid.prediction_settled', $locked, [
                'marketplace_listing_id' => $locked->marketplace_listing_id,
                'winning_option_id' => $winning->id,
                'pool_points' => $pool,
                'fee_points' => (int) $locked->fee_points,
                'stake_count' => $stakes->count(),
            ]);

            foreach ($notifications as $notice) {
                $this->notifications->notify(
                    $notice['user_id'],
                    'pointbid.prediction_settled',
                    'Prediction settled',
                    $notice['won']
                        ? 'You called it. '.number_format($notice['payout']).' points were credited.'
                        : 'Your prediction did not win this round.',
                    [
                        'pointbid_prediction_id' => $locked->id,
                        'marketplace_listing_id' => $locked->marketplace_listing_id,
                    ],
                );
            }
        });
    }

    private function voidOne(PointBidPrediction $prediction, string $reason): void
    {
        DB::transaction(function () use ($prediction, $reason): void {
            $locked = PointBidPrediction::query()->lockForUpdate()->find($prediction->id);

            if ($locked === null || $locked->isSettled()) {
                return;
            }

            $this->refundStakes($locked, 'pointbid.prediction_refunded');

            $locked->forceFill([
                'status' => PointBidPrediction::STATUS_VOIDED,
                'settled_at' => now(),
                'winning_option_id' => null,
                'fee_points' => 0,
            ])->save();

            $this->audit->log(null, 'pointbid.prediction_voided', $locked, [
                'marketplace_listing_id' => $locked->marketplace_listing_id,
                'reason' => $reason,
            ]);
        });
    }

    private function refundStakes(PointBidPrediction $prediction, string $notificationType): void
    {
        $stakes = PointBidPredictionStake::query()
            ->where('pointbid_prediction_id', $prediction->id)
            ->where('status', PointBidPredictionStake::STATUS_ACTIVE)
            ->orderBy('user_id')
            ->get();

        foreach ($stakes as $stake) {
            $this->loyalty->creditWithSource(
                $stake->user,
                (int) $stake->points,
                LoyaltyTransaction::REASON_POINTBID_REFUND,
                LoyaltyTransaction::SOURCE_POINTBID_REFUND,
                (int) $stake->id,
                'PointBid prediction refund #'.$prediction->id,
            );

            $stake->forceFill([
                'status' => PointBidPredictionStake::STATUS_REFUNDED,
                'payout_points' => 0,
                'settled_at' => now(),
            ])->save();

            $this->notifications->notify(
                $stake->user_id,
                $notificationType,
                'Prediction refunded',
                'Your '.number_format((int) $stake->points).' point stake was returned because the sale was not dual-confirmed.',
                [
                    'pointbid_prediction_id' => $prediction->id,
                    'marketplace_listing_id' => $prediction->marketplace_listing_id,
                ],
            );
        }
    }

    /**
     * @param  Collection<int, PointBidPredictionOption>  $options
     */
    private function winningOption(PointBidPrediction $prediction, Collection $options, int $price): ?PointBidPredictionOption
    {
        return match ($prediction->type) {
            PointBidPrediction::TYPE_RANGE => $options->first(fn (PointBidPredictionOption $option) => $option->containsPrice($price)),
            PointBidPrediction::TYPE_BINARY => $options->first(fn (PointBidPredictionOption $option) => $option->outcome
                === ($price >= (int) $prediction->threshold ? PointBidPredictionOption::OUTCOME_YES : PointBidPredictionOption::OUTCOME_NO)),
            PointBidPrediction::TYPE_SOLD_NOT_SOLD => $options->first(fn (PointBidPredictionOption $option) => $option->outcome
                === PointBidPredictionOption::OUTCOME_SOLD),
            default => null,
        };
    }

    private function closesAt(MarketplaceListing $listing, mixed $value): Carbon
    {
        $defaultHours = max(1, (int) config('atutu.pointbid.prediction_default_close_hours', 168));

        try {
            $closesAt = $value === null || $value === ''
                ? now()->addHours($defaultHours)
                : Carbon::parse((string) $value);
        } catch (\Throwable) {
            throw ValidationException::withMessages([
                'closes_at' => ['Provide a valid closing time.'],
            ]);
        }

        if ($closesAt->isPast()) {
            throw ValidationException::withMessages([
                'closes_at' => ['The closing time must be in the future.'],
            ]);
        }

        if ($listing->expires_at !== null && $closesAt->greaterThan($listing->expires_at)) {
            $closesAt = $listing->expires_at->copy();
        }

        return $closesAt;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return list<array{label: string, min_value?: int, max_value?: int, outcome?: string}>
     */
    private function buildOptions(string $type, array $attributes): array
    {
        if ($type === PointBidPrediction::TYPE_RANGE) {
            return $this->rangeOptions($attributes['options'] ?? null);
        }

        if ($type === PointBidPrediction::TYPE_BINARY) {
            $threshold = (int) ($attributes['threshold'] ?? 0);

            if ($threshold <= 0) {
                throw ValidationException::withMessages([
                    'threshold' => ['Set a positive hidden-price threshold.'],
                ]);
            }

            return [
                [
                    'label' => trim((string) ($attributes['yes_label'] ?? 'Yes')),
                    'outcome' => PointBidPredictionOption::OUTCOME_YES,
                ],
                [
                    'label' => trim((string) ($attributes['no_label'] ?? 'No')),
                    'outcome' => PointBidPredictionOption::OUTCOME_NO,
                ],
            ];
        }

        return [
            ['label' => 'Sold', 'outcome' => PointBidPredictionOption::OUTCOME_SOLD],
            ['label' => 'Not sold', 'outcome' => PointBidPredictionOption::OUTCOME_NOT_SOLD],
        ];
    }

    /**
     * @return list<array{label: string, min_value: int, max_value: int}>
     */
    private function rangeOptions(mixed $input): array
    {
        $maxOptions = max(2, (int) config('atutu.pointbid.max_range_options', 6));

        if (! is_array($input) || count($input) < 2 || count($input) > $maxOptions) {
            throw ValidationException::withMessages([
                'options' => ['Provide between 2 and '.$maxOptions.' price ranges.'],
            ]);
        }

        $ranges = [];

        foreach ($input as $index => $option) {
            $min = $option['min'] ?? null;
            $max = $option['max'] ?? null;

            if (! is_numeric($min) || ! is_numeric($max) || (int) $min < 0 || (int) $max < (int) $min) {
                throw ValidationException::withMessages([
                    "options.{$index}" => ['Each range needs a minimum and maximum where max is at least min.'],
                ]);
            }

            $ranges[] = [
                'label' => trim((string) ($option['label'] ?? '')),
                'min_value' => (int) $min,
                'max_value' => (int) $max,
            ];
        }

        usort($ranges, fn (array $a, array $b) => $a['min_value'] <=> $b['min_value']);

        $previousMax = null;

        foreach ($ranges as $index => $range) {
            if ($range['label'] === '') {
                $ranges[$index]['label'] = number_format($range['min_value']).' - '.Money::format($range['max_value'], (string) config('atutu.pointbid.currency', 'MMK'));
            }

            if ($previousMax !== null && $range['min_value'] <= $previousMax) {
                throw ValidationException::withMessages([
                    'options' => ['Price ranges must not overlap.'],
                ]);
            }

            $previousMax = $range['max_value'];
        }

        return array_values($ranges);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function defaultQuestion(string $type, array $attributes): string
    {
        return match ($type) {
            PointBidPrediction::TYPE_BINARY => 'Will it sell for at least '.Money::format((int) ($attributes['threshold'] ?? 0), (string) config('atutu.pointbid.currency', 'MMK')).'?',
            PointBidPrediction::TYPE_SOLD_NOT_SOLD => 'Will this item be sold?',
            default => 'Which range will the final price land in?',
        };
    }

    private function feeBps(): int
    {
        return max(0, min(10000, (int) config('atutu.pointbid.prediction_fee_bps', 500)));
    }
}
