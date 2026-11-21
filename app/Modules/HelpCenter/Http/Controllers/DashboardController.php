<?php

namespace App\Modules\HelpCenter\Http\Controllers;

use App\Modules\HelpCenter\Services\ReportsService;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Http\JsonResponse;

/**
 * What the help centre looks like from above: how much has been written and
 * which answers carry the most traffic.
 */
class DashboardController extends HelpCenterController
{
    public function __construct(private readonly ReportsService $reports) {}

    public function show(SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);

        return response()->json($this->reports->overview($workspace));
    }
}
