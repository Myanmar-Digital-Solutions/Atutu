<?php

namespace App\Modules\Suite\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Suite\Support\SuitePortal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The front desk of a workspace's public side.
 *
 * One cheap call tells a page which doors this shop has opened — its help centre,
 * its ticket form, its lead form — so it never renders a form that will be
 * refused. What it says is what the shop already shows the street: its name and
 * its logo. Which app then answers is decided by the workspace's own settings,
 * and a workspace that has opened nothing simply says so.
 */
class SuitePortalController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $workspace = SuitePortal::find((string) $request->route('workspace'));

        abort_if($workspace === null, 404, 'No such workspace.');

        return response()->json(SuitePortal::brief($workspace));
    }
}
