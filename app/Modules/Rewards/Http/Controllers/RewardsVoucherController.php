<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Http\Controllers;

use App\Modules\Rewards\Models\RewardOutlet;
use App\Modules\Rewards\Models\RewardVoucher;
use App\Modules\Rewards\Services\RewardVoucherService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The member's vouchers: what is still usable, what has been spent, and what is
 * about to lapse. Redemption is one-time and dated, which is what the programme
 * promises at the till.
 */
class RewardsVoucherController extends Controller
{
    public function __construct(private readonly RewardVoucherService $vouchers) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(['all', ...RewardVoucher::STATUSES])],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
            'before_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $limit = (int) ($validated['limit'] ?? 20);

        $vouchers = RewardVoucher::query()
            ->with(['merchant:id,slug,name,name_my', 'outlet:id,name,city'])
            ->where('user_id', $request->user()->id)
            ->when(
                isset($validated['status']) && $validated['status'] !== 'all',
                fn (Builder $query) => $query->where('status', $validated['status']),
            )
            ->when(
                isset($validated['before_id']),
                fn (Builder $query) => $query->where('id', '<', (int) $validated['before_id']),
            )
            ->latest('id')
            ->limit($limit + 1)
            ->get();

        $hasMore = $vouchers->count() > $limit;
        $page = $vouchers->take($limit);

        return response()->json([
            'data' => $page
                ->map(fn (RewardVoucher $voucher) => $this->vouchers->payload($voucher))
                ->values()
                ->all(),
            'next_before_id' => $hasMore && $page->isNotEmpty() ? (int) $page->last()->id : null,
            'meta' => [
                'available' => RewardVoucher::query()
                    ->where('user_id', $request->user()->id)
                    ->where('status', RewardVoucher::STATUS_ISSUED)
                    ->where(fn (Builder $query) => $query
                        ->whereNull('expires_at')
                        ->orWhere('expires_at', '>', now()))
                    ->count(),
                'expiring_soon' => RewardVoucher::query()
                    ->where('user_id', $request->user()->id)
                    ->where('status', RewardVoucher::STATUS_ISSUED)
                    ->whereNotNull('expires_at')
                    ->whereBetween('expires_at', [now(), Carbon::now()->addDays((int) config('atutu.rewards.expiry_warn_days', 30))])
                    ->count(),
            ],
        ]);
    }

    public function redeem(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:32'],
            'outlet_id' => ['nullable', 'integer', 'min:1'],
            'order_id' => ['nullable', 'integer', 'min:1'],
            'spend_amount' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
        ]);

        $outlet = null;

        if (isset($validated['outlet_id'])) {
            $outlet = RewardOutlet::query()
                ->where('id', (int) $validated['outlet_id'])
                ->where('is_active', true)
                ->first();

            if ($outlet === null) {
                throw ValidationException::withMessages(['outlet_id' => ['That outlet is not taking vouchers.']]);
            }
        }

        $voucher = $this->vouchers->redeem(
            $request->user(),
            (string) $validated['code'],
            $outlet,
            isset($validated['order_id']) ? (int) $validated['order_id'] : null,
            (int) ($validated['spend_amount'] ?? 0),
        );

        return response()->json([
            'data' => $this->vouchers->payload($voucher->load(['merchant:id,slug,name,name_my', 'outlet:id,name,city'])),
            'message' => $voucher->title.' redeemed.',
        ]);
    }
}