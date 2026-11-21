<?php

namespace App\Modules\Rewards\Http\Controllers;

use App\Modules\Memberships\Models\LoyaltyTransaction;
use App\Modules\Memberships\Services\LoyaltyService;
use App\Modules\Rewards\Support\EarnProgram;
use App\Modules\Rewards\Support\TierProgram;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RewardsController extends Controller
{
    public function show(Request $request, LoyaltyService $loyalty): JsonResponse
    {
        $user = $request->user();
        $account = $loyalty->account($user);
        $tier = TierProgram::summary((int) $account->lifetime_spend);

        $transactions = LoyaltyTransaction::query()
            ->where('user_id', $user->id)
            ->where('points', '!=', 0)
            ->latest('id')
            ->limit((int) config('atutu.loyalty.history_limit', 30))
            ->get()
            ->map(fn (LoyaltyTransaction $transaction) => $this->transactionPayload($transaction))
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
            ],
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

        return response()->json([
            'data' => $transactions
                ->map(fn (LoyaltyTransaction $transaction) => $this->transactionPayload($transaction))
                ->values()
                ->all(),
            'next_before_id' => $hasMore ? (int) $transactions->last()->id : null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function transactionPayload(LoyaltyTransaction $transaction): array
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
        ];
    }
}
