<?php

namespace App\Modules\Trade\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Trade\Services\FxService;
use App\Modules\Trade\Support\TradeMoney;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TradeFxController extends Controller
{
    public function __construct(private readonly FxService $fx) {}

    public function rates(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'base' => ['nullable', 'string', 'size:3'],
        ]);

        return response()->json([
            'data' => $this->fx->latest($validated['base'] ?? null)->map(fn ($rate) => [
                'id' => $rate->id,
                'base_currency' => $rate->base_currency,
                'quote_currency' => $rate->quote_currency,
                'rate' => (float) $rate->rate,
                'source' => $rate->source,
                'effective_at' => optional($rate->effective_at)->toIso8601String(),
                'expires_at' => optional($rate->expires_at)->toIso8601String(),
            ])->all(),
            'meta' => [
                'currency' => TradeMoney::currency(),
            ],
        ]);
    }

    public function convert(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'amount' => ['required', 'integer', 'min:0'],
            'from' => ['required', 'string', 'size:3'],
            'to' => ['required', 'string', 'size:3'],
        ]);

        $converted = $this->fx->convert(
            (int) $validated['amount'],
            $validated['from'],
            $validated['to'],
        );

        if ($converted === null) {
            return response()->json([
                'message' => 'No active exchange rate for this currency pair.',
                'code' => 'fx_rate_missing',
                'errors' => ['to' => ['No active exchange rate for this currency pair.']],
            ], 422);
        }

        return response()->json(['data' => $converted]);
    }
}
