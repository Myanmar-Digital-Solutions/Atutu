<?php

namespace App\Modules\Wallet\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Wallet\Models\Currency;
use App\Modules\Wallet\Services\CurrencyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class CurrencyController extends Controller
{
    public function index(CurrencyService $currencies): JsonResponse
    {
        return response()->json([
            'default' => $currencies->defaultCode(),
            'currencies' => $currencies->active()
                ->map(fn (Currency $currency): array => [
                    'code' => $currency->code,
                    'name' => $currency->name,
                    'symbol' => $currency->symbol,
                    'minor_units' => (int) $currency->minor_units,
                ])
                ->values()
                ->all(),
        ]);
    }

    /**
     * Latest FX rates for a base currency (defaults to the request market).
     */
    public function rates(Request $request, CurrencyService $currencies): JsonResponse
    {
        $validated = $request->validate([
            'base' => ['sometimes', 'string', 'size:3'],
        ]);

        $base = strtoupper(trim((string) ($validated['base'] ?? $currencies->defaultCode())));

        if ($currencies->find($base) === null) {
            throw ValidationException::withMessages([
                'base' => ['Unknown currency code.'],
            ]);
        }

        return response()->json([
            'base' => $base,
            'generated_at' => now()->toIso8601String(),
            'rates' => $currencies->ratesFrom($base),
        ]);
    }
}
