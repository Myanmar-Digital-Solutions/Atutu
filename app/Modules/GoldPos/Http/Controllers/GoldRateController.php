<?php

namespace App\Modules\GoldPos\Http\Controllers;

use App\Modules\GoldPos\Models\Rate;
use App\Modules\GoldPos\Services\RateService;
use App\Modules\GoldPos\Support\GoldPayload;
use App\Modules\GoldPos\Support\GoldUnits;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The day's prices.
 *
 * A card is one line per purity and a correction replaces it rather than joining
 * it, because a shop that fixed its morning price in the afternoon has one price
 * that day — and a ticket weighed later has to be weighed against the same one.
 */
class GoldRateController extends GoldPosController
{
    public function __construct(
        private readonly RateService $rates,
    ) {}

    public function card(Request $request, SuiteContext $context, string $kind): JsonResponse
    {
        $workspace = $this->authorize($context);
        $this->assertKind($kind);

        return response()->json([
            'card' => $this->rates->card($workspace, $kind, $this->branchId($request), $this->day($request)),
            'ladder' => $this->rates->ladder($workspace),
            'unit' => $this->unit($request, $context),
            'units' => GoldPayload::units($this->units($context)),
            'max_price' => RateService::MAX_PRICE,
        ]);
    }

    public function publish(Request $request, SuiteContext $context, string $kind): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_WRITE);
        $this->assertKind($kind);
        $validated = $request->validate([
            'effective_on' => ['nullable', 'date'],
            'branch_id' => ['nullable', 'integer'],
            'lines' => ['required', 'array', 'min:1', 'max:'.config('atutu.suite.gold.lines_max', 60)],
            'lines.*.fineness' => ['required', 'integer', 'min:'.GoldUnits::MIN_FINENESS, 'max:'.GoldUnits::MAX_FINENESS],
            'lines.*.price_per_kyattha' => ['required', 'integer', 'min:0', 'max:'.RateService::MAX_PRICE],
            'lines.*.making_charge_per_kyattha' => ['nullable', 'integer', 'min:0', 'max:'.RateService::MAX_PRICE],
            'lines.*.wastage_bps' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'lines.*.note' => ['nullable', 'string', 'max:200'],
        ]);

        $rows = $this->rates->publish(
            $workspace,
            $kind,
            $validated['effective_on'] ?? null,
            (array) $validated['lines'],
            $validated['branch_id'] ?? null,
            $context->member(),
        );

        return response()->json([
            'card' => $this->rates->card($workspace, $kind, $validated['branch_id'] ?? null, $validated['effective_on'] ?? null),
            'published' => $rows->map(static fn (Rate $rate): array => GoldPayload::rate($rate))->values()->all(),
        ], 201);
    }

    public function history(Request $request, SuiteContext $context, string $kind): JsonResponse
    {
        $workspace = $this->authorize($context);
        $this->assertKind($kind);
        $validated = $request->validate(['days' => ['nullable', 'integer', 'min:1', 'max:3650']]);

        $rows = $this->rates->history(
            $workspace,
            $kind,
            $this->branchId($request),
            isset($validated['days']) ? (int) $validated['days'] : null,
        );

        return response()->json([
            'data' => $rows->map(static fn (Rate $rate): array => GoldPayload::rate($rate))->values()->all(),
            'meta' => ['total' => $rows->count(), 'kind' => $kind],
        ]);
    }

    private function assertKind(string $kind): void
    {
        abort_unless(in_array($kind, Rate::KINDS, true), 404, 'A rate card is either the price the shop buys at or the price it sells at.');
    }
}
