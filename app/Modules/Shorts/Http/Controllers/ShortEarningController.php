<?php

namespace App\Modules\Shorts\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shorts\Models\Short;
use App\Modules\Shorts\Models\ShortTip;
use App\Modules\Shorts\Services\ShortEarnings;
use App\Modules\Shorts\Services\ShortTips;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The money end of Shorts: a viewer paying for a clip, and a creator reading what
 * their clips have earned.
 *
 * The tip endpoint is deliberately thin — the ledger rules live in ShortTips — because
 * the only authority that may move a balance is the wallet service, and a second copy
 * of those rules in a controller is how a payout ends up disagreeing with a balance.
 */
class ShortEarningController extends Controller
{
    public function __construct(private readonly ShortTips $tips) {}

    /**
     * POST /shorts/{short}/tip
     */
    public function tip(Request $request, Short $short, WalletService $wallets): JsonResponse
    {
        $fan = $request->user();

        abort_if($fan === null, 401, 'Sign in to tip a creator.');

        $validated = $request->validate([
            'amount' => ['required', 'integer', 'min:1'],
            'message' => ['nullable', 'string', 'max:255'],
            'anonymous' => ['nullable', 'boolean'],
        ]);

        $tip = $this->tips->tip($fan, $short, $validated);

        return response()->json([
            'data' => $this->present($tip),
            'balance' => (int) $wallets->wallet($fan)->balance,
        ], 201);
    }

    /**
     * GET /shorts/creator/earnings — the signed-in creator's own desk.
     */
    public function studio(Request $request, ShortEarnings $earnings): JsonResponse
    {
        $creator = $request->user();

        abort_if($creator === null, 401, 'Sign in to see your earnings.');

        return response()->json(['data' => $earnings->studio($creator)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(ShortTip $tip): array
    {
        return [
            'id' => (int) $tip->id,
            'short_id' => $tip->short_id === null ? null : (int) $tip->short_id,
            'gross' => (int) $tip->amount,
            'fee' => (int) $tip->fee,
            'net' => (int) $tip->net_amount,
            'currency' => $tip->currency,
            'anonymous' => (bool) $tip->anonymous,
            'message' => $tip->message,
            'at' => $tip->created_at?->toIso8601String(),
        ];
    }
}
