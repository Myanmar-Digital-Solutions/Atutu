<?php

namespace App\Modules\Rewards\Http\Controllers;

use App\Modules\Memberships\Models\LoyaltyTransaction;
use App\Modules\Memberships\Services\LoyaltyService;
use App\Modules\Rewards\Models\RewardPointBatch;
use App\Modules\Rewards\Models\RewardVoucher;
use App\Modules\Rewards\Services\RewardCityCashService;
use App\Modules\Rewards\Services\RewardMemberCardService;
use App\Modules\Rewards\Services\RewardPointsService;
use App\Modules\Rewards\Support\EarnProgram;
use App\Modules\Rewards\Support\TierProgram;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class RewardsController extends Controller
{
    public function __construct(
        private readonly RewardPointsService $points,
        private readonly RewardCityCashService $cityCash,
        private readonly RewardMemberCardService $cards,
    ) {}

    public function show(Request $request, LoyaltyService $loyalty): JsonResponse
    {
        $user = $request->user();
        $account = $loyalty->account($user);
        $tier = TierProgram::summary((int) $account->lifetime_spend);
        $forecast = $this->points->forecast($user);

        $transactions = LoyaltyTransaction::query()
            ->where('user_id', $user->id)
            ->where('points', '!=', 0)
            ->latest('id')
            ->limit((int) config('atutu.loyalty.history_limit', 30))
            ->get();

        $expiries = $this->expiryByTransaction($transactions->pluck('id')->all());

        $transactions = $transactions
            ->map(fn (LoyaltyTransaction $transaction) => $this->transactionPayload(
                $transaction,
                $expiries->get((int) $transaction->id),
            ))
            ->values()
            ->all();

        return response()->json([
            'data' => [
                'points_balance' => (int) $account->points_balance,
                'lifetime_points' => (int) $account->lifetime_points,
                'lifetime_spend' => (int) $account->lifetime_spend,
                'point_value' => (int) config('atutu.loyalty.point_value', 1),
                'earn_amount' => (int) config('atutu.loyalty.earn_amount', 1000),
                'points_per_amount' => (int) config('atutu.loyalty.points_per_amount', 1),
                'max_redeem_percent' => (int) config('atutu.loyalty.max_redeem_percent', 50),
                'currency' => (string) config('atutu.shop.currency', 'MMK'),
                'tier' => $tier['tier'],
                'next_tier' => $tier['next_tier'],
                'tier_progress' => $tier['tier_progress'],
                'spend_to_next' => $tier['spend_to_next'],
                'tiers' => TierProgram::tiers(),
                'sources' => $loyalty->program(),
                'membership_multiplier' => $loyalty->membershipMultiplier($user),
                'transactions' => $transactions,
                'city_cash_balance' => (int) $this->cityCash->account($user)->balance,
                'city_cash_currency' => $this->cityCash->currency(),
                'city_cash_per_point' => max(1, (int) config('atutu.rewards.city_cash_per_point', 1)),
                'card' => $this->cards->payload($this->cards->current($user)),
                'expiry' => [
                    'open_points' => $forecast['open_points'],
                    'open_batches' => $forecast['open_batches'],
                    'expiring_soon_points' => $forecast['expiring_soon_points'],
                    'next_expiry_at' => $forecast['next_expiry_at'],
                    'warn_days' => $forecast['warn_days'],
                    'rule' => $forecast['expiry_rule'],
                ],
                'vouchers' => [
                    'available' => RewardVoucher::query()
                        ->where('user_id', $user->id)
                        ->where('status', RewardVoucher::STATUS_ISSUED)
                        ->where(fn (Builder $query) => $query
                            ->whereNull('expires_at')
                            ->orWhere('expires_at', '>', now()))
                        ->count(),
                    'redeemed' => RewardVoucher::query()
                        ->where('user_id', $user->id)
                        ->where('status', RewardVoucher::STATUS_REDEEMED)
                        ->count(),
                ],
            ],
        ]);
    }

    /**
     * The expiry ledger: which earn expires when, and how much is about to lapse.
     */
    public function expiry(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'warn_days' => ['nullable', 'integer', 'min:1', 'max:365'],
        ]);

        $forecast = $this->points->forecast(
            $request->user(),
            isset($validated['warn_days']) ? (int) $validated['warn_days'] : null,
        );

        $expired = RewardPointBatch::query()
            ->with('merchant:id,name,name_my,slug')
            ->where('user_id', $request->user()->id)
            ->where('status', RewardPointBatch::STATUS_EXPIRED)
            ->latest('expired_at')
            ->limit(5)
            ->get()
            ->map(fn (RewardPointBatch $batch) => $this->points->batchPayload($batch))
            ->values()
            ->all();

        return response()->json([
            'data' => $forecast + [
                'recently_expired' => $expired,
                'balance' => $this->points->balance($request->user()),
            ],
        ]);
    }

    public function card(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->cards->payload($this->cards->current($request->user())),
        ]);
    }

    public function issueCard(Request $request): JsonResponse
    {
        $card = $this->cards->issue($request->user());

        return response()->json([
            'data' => $this->cards->payload($card),
            'message' => 'Your City Rewards card is ready to show at the till.',
        ]);
    }

    public function suspendCard(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->cards->payload($this->cards->suspend($request->user())),
            'message' => 'Your card is suspended until you replace it.',
        ]);
    }

    public function replaceCard(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->cards->payload($this->cards->replace($request->user())),
            'message' => 'A new card number has been issued.',
        ]);
    }

    public function history(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
            'reason' => ['nullable', 'string', 'in:'.implode(',', [
                LoyaltyTransaction::REASON_EARNED,
                LoyaltyTransaction::REASON_REDEEMED,
                LoyaltyTransaction::REASON_REFUNDED,
                LoyaltyTransaction::REASON_REVERSED,
                LoyaltyTransaction::REASON_ADJUSTMENT,
                LoyaltyTransaction::REASON_EXPIRED,
            ])],
        ]);

        $limit = (int) ($validated['limit'] ?? 20);

        $transactions = LoyaltyTransaction::query()
            ->where('user_id', $request->user()->id)
            ->where('points', '!=', 0)
            ->when(
                isset($validated['before_id']),
                fn ($query) => $query->where('id', '<', (int) $validated['before_id']),
            )
            ->when(
                isset($validated['reason']),
                fn ($query) => $query->where('reason', $validated['reason']),
            )
            ->latest('id')
            ->limit($limit + 1)
            ->get();

        $hasMore = $transactions->count() > $limit;
        $transactions = $transactions->take($limit);

        $expiries = $this->expiryByTransaction($transactions->pluck('id')->all());

        return response()->json([
            'data' => $transactions
                ->map(fn (LoyaltyTransaction $transaction) => $this->transactionPayload(
                    $transaction,
                    $expiries->get((int) $transaction->id),
                ))
                ->values()
                ->all(),
            'next_before_id' => $hasMore ? (int) $transactions->last()->id : null,
        ]);
    }

    /**
     * The expiry each earn carries, keyed by the ledger entry that opened it, so a
     * history page shows dates without a query per row.
     *
     * @param  list<int>  $transactionIds
     * @return \Illuminate\Support\Collection<int, Carbon>
     */
    private function expiryByTransaction(array $transactionIds): \Illuminate\Support\Collection
    {
        if ($transactionIds === []) {
            return collect();
        }

        return RewardPointBatch::query()
            ->whereIn('loyalty_transaction_id', $transactionIds)
            ->get(['loyalty_transaction_id', 'expires_at'])
            ->filter(fn (RewardPointBatch $batch) => $batch->expires_at !== null)
            ->mapWithKeys(fn (RewardPointBatch $batch) => [(int) $batch->loyalty_transaction_id => $batch->expires_at]);
    }

    /**
     * @return array<string, mixed>
     */
    private function transactionPayload(LoyaltyTransaction $transaction, ?Carbon $expiresAt = null): array
    {
        return [
            'id' => $transaction->id,
            'points' => (int) $transaction->points,
            'spend_amount' => (int) $transaction->spend_amount,
            'reason' => $transaction->reason,
            'source' => $transaction->source,
            'source_label' => $transaction->source !== null
                ? EarnProgram::rule($transaction->source)['label']
                : null,
            'order_id' => $transaction->order_id,
            'note' => $transaction->note,
            'balance_after' => (int) $transaction->balance_after,
            'created_at' => optional($transaction->created_at)->toIso8601String(),
            'expires_at' => $expiresAt?->toIso8601String(),
        ];
    }
}