<?php

namespace App\Modules\Mate\Http\Controllers;

use App\Modules\Mate\Models\MateWallet;
use App\Modules\Mate\Support\MateDiamonds;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Diamonds: the balance, the bundles, the free daily handful, and VIP days.
 *
 * Every figure on this screen is a ledger row, and every write here goes through the ledger. The
 * member's statement is exposed deliberately — a social currency people cannot audit is a currency
 * they stop spending.
 *
 * Buying is a debit against the real ATT wallet, so `buy` is rate limited like a payment and the
 * pack list comes from config rather than a table an operator has to migrate.
 */
class MateWalletController extends Controller
{
    public function __construct(private readonly MateDiamonds $diamonds) {}

    /**
     * GET /api/v1/mate/wallet
     */
    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->diamonds->balance($request->user())]);
    }

    /**
     * POST /api/v1/mate/wallet/buy
     */
    public function buy(Request $request): JsonResponse
    {
        $data = $request->validate([
            'pack' => ['required', 'string', 'max:24'],
        ]);

        return response()->json(['data' => $this->diamonds->buy($request->user(), (string) $data['pack'])], 201);
    }

    /**
     * POST /api/v1/mate/wallet/daily
     *
     * Returns `null` diamonds when today's grant was already claimed, which is the answer the
     * screen needs to grey the button out instead of showing an error for a normal second tap.
     */
    public function daily(Request $request): JsonResponse
    {
        $grant = $this->diamonds->dailyGrant($request->user());

        return response()->json([
            'data' => $grant === null
                ? ['diamonds' => 0, 'claimed' => false, 'balance' => (int) MateWallet::forUser($request->user()->id)->diamonds]
                : $grant + ['claimed' => true],
        ]);
    }

    /**
     * POST /api/v1/mate/wallet/vip
     */
    public function vip(Request $request): JsonResponse
    {
        $data = $request->validate([
            'days' => ['required', 'integer', 'min:1', 'max:365'],
        ]);

        return response()->json(['data' => $this->diamonds->buyVip($request->user(), (int) $data['days'])], 201);
    }

    /**
     * GET /api/v1/mate/wallet/statement
     */
    public function statement(Request $request): JsonResponse
    {
        return response()->json([
            'data' => ['entries' => $this->diamonds->statement($request->user(), (int) $request->query('limit', 30))],
        ]);
    }
}
