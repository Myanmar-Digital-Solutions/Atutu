<?php

namespace App\Modules\GoldPos\Http\Controllers;

use App\Modules\GoldPos\Services\ReportsService;
use App\Modules\GoldPos\Support\GoldPayload;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The reports a gold shop is run from: what each counter holds and trades, what
 * the bench loses, how the takings were paid, and who owes what against whose
 * ornament.
 *
 * Every figure here is counted from the same rows the tickets were posted against,
 * which is the whole point of the app — a report that disagrees with the drawer is
 * worse than no report.
 */
class GoldReportController extends GoldPosController
{
    public function __construct(
        private readonly ReportsService $reports,
    ) {}

    public function snapshot(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context);

        return response()->json([
            'snapshot' => $this->reports->snapshot($workspace, $this->branchId($request), $this->day($request)),
        ]);
    }

    public function turnover(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context);
        [$from, $to] = $this->period($request);
        $units = $this->units($context);
        $unit = $this->unit($request, $context);

        $book = $this->reports->turnover($workspace, $from, $to, $this->branchId($request));

        return response()->json($book + [
            'rows' => $this->weigh($book['rows'], $units, $unit, 'gross_weight_ug'),
        ]);
    }

    public function branches(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context);
        [$from, $to] = $this->period($request);
        $units = $this->units($context);
        $unit = $this->unit($request, $context);

        $rows = array_map(
            static fn (array $row): array => $row + [
                'stock_weight' => GoldPayload::weight($units, $unit, (int) ($row['stock']['weight_ug'] ?? 0)),
                'custody_weight' => GoldPayload::weight($units, $unit, (int) ($row['custody']['weight_ug'] ?? 0)),
            ],
            $this->reports->byBranch($workspace, $from, $to),
        );

        return response()->json([
            'data' => $rows,
            'meta' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'currency' => $workspace->currencyCode()],
        ]);
    }

    public function wastage(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context);
        [$from, $to] = $this->period($request);
        $units = $this->units($context);
        $unit = $this->unit($request, $context);

        $book = $this->reports->wastage($workspace, $from, $to, $this->branchId($request));

        return response()->json($book + [
            'by_fineness' => $this->weigh($book['by_fineness'], $units, $unit),
            'wastage' => GoldPayload::weight($units, $unit, (int) $book['wastage_ug']),
        ]);
    }

    public function pawnBook(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context);
        $units = $this->units($context);
        $unit = $this->unit($request, $context);

        $book = $this->reports->pawnBook($workspace, $this->branchId($request));

        return response()->json([
            'rows' => $this->weigh($book['rows'], $units, $unit),
            'totals' => $book['totals'] + GoldPayload::weight($units, $unit, (int) $book['totals']['weight_ug']),
            'currency' => $workspace->currencyCode(),
        ]);
    }

    public function methods(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context);
        [$from, $to] = $this->period($request);

        return response()->json([
            'data' => $this->reports->byMethod($workspace, $from, $to, $this->branchId($request)),
            'meta' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'currency' => $workspace->currencyCode()],
        ]);
    }

    /**
     * One counter's shift: what it handled and what it earned, read by day.
     */
    public function counter(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context);
        $units = $this->units($context);
        $unit = $this->unit($request, $context);
        [$from, $to] = $this->period($request);
        $branchId = $this->branchId($request);

        // A day at a time is a query each, so the shift sheet reads a quarter
        // rather than the shop's whole history.
        if ($from->lessThan($to->copy()->subDays(92))) {
            $from = $to->copy()->subDays(92)->startOfDay();
        }

        $rows = [];

        for ($day = $from->copy(); $day->lessThanOrEqualTo($to); $day->addDay()) {
            $handled = $this->reports->handled($workspace, $day, $branchId, $day->copy());

            $rows[] = $handled + ['on' => $day->toDateString()] + GoldPayload::weight($units, $unit, (int) $handled['gross_weight_ug']);
        }

        return response()->json([
            'data' => array_reverse($rows),
            'meta' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'currency' => $workspace->currencyCode()],
        ]);
    }
}
