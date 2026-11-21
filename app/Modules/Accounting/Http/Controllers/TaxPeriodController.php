<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Modules\Accounting\Models\TaxPeriod;
use App\Modules\Accounting\Services\TaxPeriodService;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Tax periods and the return that goes in for them.
 *
 * Reading a period is a live calculation; filing one freezes it. The two are
 * separate verbs so a screen can never report by accident.
 */
class TaxPeriodController extends AccountingController
{
    public function index(Request $request, SuiteContext $context, TaxPeriodService $tax): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);

        return response()->json($tax->index($workspace) + [
            'meta' => ['currency' => $workspace->currencyCode()],
        ]);
    }

    /**
     * The period a date falls in, opened if it does not exist yet.
     */
    public function show(Request $request, SuiteContext $context, TaxPeriodService $tax): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);
        $validated = $request->validate([
            'on' => ['nullable', 'date'],
            'frequency' => ['nullable', 'string', 'in:'.implode(',', TaxPeriodService::FREQUENCIES)],
        ]);

        $period = $tax->resolve(
            $workspace,
            $this->day($request, 'on') ?? now(),
            (string) ($validated['frequency'] ?? TaxPeriodService::FREQUENCY_MONTHLY),
        );

        return response()->json(['period' => TaxPeriodService::payload($period)]);
    }

    public function file(
        Request $request,
        SuiteContext $context,
        TaxPeriodService $tax,
        int $period,
    ): JsonResponse {
        $workspace = $this->authorize($context);
        $row = $this->find($context, TaxPeriod::class, $period, 'No such tax period in this workspace.');
        $validated = $request->validate([
            'filed_on' => ['nullable', 'date'],
            'filing_reference' => ['required', 'string', 'max:80'],
            'output_tax' => ['nullable', 'integer', 'min:0'],
            'input_tax' => ['nullable', 'integer', 'min:0'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $row = $tax->file($workspace, $context->member(), $row, $validated);

        return response()->json([
            'period' => TaxPeriodService::payload($row),
            'amended' => (int) $row->filings > 1,
        ]);
    }

    /**
     * Put the figures back in motion: only useful before the return is really in.
     */
    public function reopen(SuiteContext $context, TaxPeriodService $tax, int $period): JsonResponse
    {
        $workspace = $this->authorize($context);
        $row = $this->find($context, TaxPeriod::class, $period, 'No such tax period in this workspace.');

        return response()->json(['period' => TaxPeriodService::payload($tax->reopen($workspace, $row))]);
    }
}
