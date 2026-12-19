<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Http\Controllers;

use App\Modules\Memberships\Services\LoyaltyService;
use App\Modules\Rewards\Models\RewardGift;
use App\Modules\Rewards\Services\RewardCityCashService;
use App\Modules\Rewards\Services\RewardGiftService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * City Gift and the City Cash MMK balance that pays for it, plus the offset quote
 * that tells a member how much of a bill their points can cover at the till.
 */
class RewardsCityCashController extends Controller
{
    public function __construct(
        private readonly RewardCityCashService $cityCash,
        private readonly RewardGiftService $gifts,
        private readonly LoyaltyService $loyalty,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
            'before_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $user = $request->user();
        $account = $this->cityCash->account($user);
        $limit = (int) ($validated['limit'] ?? 20);
        $ledger = $this->cityCash->ledger($user, $limit + 1, isset($validated['before_id']) ? (int) $validated['before_id'] : null);
        $entries = array_slice($ledger, 0, $limit);

        return response()->json([
            'data' => [
                'balance' => (int) $account->balance,
                'currency' => $account->currency,
                'lifetime_credit' => (int) $account->lifetime_credit,
                'lifetime_debit' => (int) $account->lifetime_debit,
                'city_cash_per_point' => max(1, (int) config('atutu.rewards.city_cash_per_point', 1)),
                'min_convert_points' => (int) config('atutu.rewards.min_convert_points', 100),
                'points_balance' => $this->loyalty->balance($user),
                'ledger' => $entries,
                'next_before_id' => count($ledger) > $limit && $entries !== [] ? (int) end($entries)['id'] : null,
            ],
        ]);
    }

    /**
     * How much of a bill the member can cover right now, and what converting
     * points would add.
     */
    public function quote(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'amount' => ['required', 'integer', 'min:1', 'max:1000000000'],
        ]);

        return response()->json([
            'data' => $this->cityCash->quoteOffset($request->user(), (int) $validated['amount']),
        ]);
    }

    public function convert(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'points' => ['required', 'integer', 'min:1', 'max:100000000'],
        ]);

        $result = $this->cityCash->convert($request->user(), (int) $validated['points']);

        return response()->json([
            'data' => $result,
            'message' => number_format($result['city_cash_credited']).' '.$result['currency'].' added to City Cash.',
        ]);
    }

    public function gifts(Request $request): JsonResponse
    {
        $gifts = RewardGift::query()
            ->where('is_active', true)
            ->when(
                $request->filled('kind'),
                fn (Builder $query) => $query->where('kind', (string) $request->query('kind')),
            )
            ->orderBy('position')
            ->orderBy('name')
            ->get();

        return response()->json([
            'data' => $gifts
                ->map(fn (RewardGift $gift) => $this->gifts->payload($gift))
                ->values()
                ->all(),
            'meta' => [
                'currency' => $this->cityCash->currency(),
                'balance' => $this->cityCash->balance($request->user()),
                'points_balance' => $this->loyalty->balance($request->user()),
            ],
        ]);
    }

    public function purchaseGift(Request $request, RewardGift $gift): JsonResponse
    {
        $validated = $request->validate([
            'paid_with' => ['required', Rule::in([RewardGiftService::PAID_WITH_CITY_CASH, RewardGiftService::PAID_WITH_POINTS])],
        ]);

        $result = $this->gifts->purchase($request->user(), $gift, (string) $validated['paid_with']);

        return response()->json([
            'data' => $result,
            'message' => $gift->name.' is in your rewards.',
        ]);
    }
}