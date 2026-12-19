<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Http\Controllers;

use App\Modules\Rewards\Models\RewardTelcoOperator;
use App\Modules\Rewards\Models\RewardTelcoTopup;
use App\Modules\Rewards\Services\RewardCityCashService;
use App\Modules\Rewards\Services\RewardTelcoService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Mobile top-ups with City Cash, plus the operator list that drives the keypad.
 * Wallet-funded airtime stays in the Bills mini app; this lane is the reward
 * programme's own.
 */
class RewardsTelcoController extends Controller
{
    public function __construct(
        private readonly RewardTelcoService $telco,
        private readonly RewardCityCashService $cityCash,
    ) {}

    public function operators(Request $request): JsonResponse
    {
        $operators = RewardTelcoOperator::query()
            ->where('is_active', true)
            ->orderBy('position')
            ->orderBy('name')
            ->get();

        return response()->json([
            'data' => $operators
                ->map(fn (RewardTelcoOperator $operator) => $this->telco->operatorPayload($operator))
                ->values()
                ->all(),
            'meta' => [
                'currency' => $this->cityCash->currency(),
                'balance' => $this->cityCash->balance($request->user()),
                'max_amount' => (int) config('atutu.rewards.telco_max_amount', 100000),
            ],
        ]);
    }

    public function topups(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
            'before_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $limit = (int) ($validated['limit'] ?? 20);

        $topups = RewardTelcoTopup::query()
            ->with('operator:id,slug,name,name_my,denominations,position,is_active')
            ->where('user_id', $request->user()->id)
            ->when(
                isset($validated['before_id']),
                fn (Builder $query) => $query->where('id', '<', (int) $validated['before_id']),
            )
            ->latest('id')
            ->limit($limit + 1)
            ->get();

        $hasMore = $topups->count() > $limit;
        $page = $topups->take($limit);

        return response()->json([
            'data' => $page
                ->map(fn (RewardTelcoTopup $topup) => $this->telco->topupPayload($topup))
                ->values()
                ->all(),
            'next_before_id' => $hasMore && $page->isNotEmpty() ? (int) $page->last()->id : null,
        ]);
    }

    public function topup(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'operator' => ['required', 'string', 'max:40'],
            'phone' => ['required', 'string', 'max:24'],
            'amount' => ['required', 'integer', 'min:1', 'max:1000000000'],
        ]);

        $operator = RewardTelcoOperator::query()
            ->where('slug', $validated['operator'])
            ->where('is_active', true)
            ->first();

        if ($operator === null) {
            throw ValidationException::withMessages(['operator' => ['That operator is not available.']]);
        }

        $topup = $this->telco->topUp(
            $request->user(),
            $operator,
            (string) $validated['phone'],
            (int) $validated['amount'],
        );

        return response()->json([
            'data' => $this->telco->topupPayload($topup),
            'message' => number_format((int) $validated['amount']).' of airtime sent to '.$topup->phone.'.',
            'meta' => ['balance' => $this->cityCash->balance($request->user())],
        ]);
    }
}