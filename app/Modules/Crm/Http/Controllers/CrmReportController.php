<?php

namespace App\Modules\Crm\Http\Controllers;

use App\Modules\Crm\Models\Pipeline;
use App\Modules\Crm\Services\ReportsService;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The two questions the sales side is asked: where is the money, and what is it
 * likely to become.
 */
class CrmReportController extends CrmController
{
    public function funnel(Request $request, SuiteContext $context, ReportsService $reports): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);
        $validated = $request->validate(['pipeline_id' => ['nullable', 'integer']]);

        $pipeline = ($validated['pipeline_id'] ?? null) === null
            ? null
            : $this->find($context, Pipeline::class, (int) $validated['pipeline_id'], 'No such pipeline in this workspace.');

        return response()->json(['funnel' => $reports->funnel($workspace, $pipeline)]);
    }

    public function summary(Request $request, SuiteContext $context, ReportsService $reports): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);
        [$from, $to] = $this->period($request);

        return response()->json(['summary' => $reports->summary($workspace, $from, $to)]);
    }
}
