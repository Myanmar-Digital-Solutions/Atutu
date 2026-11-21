<?php

namespace App\Modules\Economy\Http\Controllers;

use App\Modules\Economy\Services\GoService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The on-the-go cockpit: one call that answers what a member can act on right now.
 */
class GoController extends Controller
{
    public function overview(Request $request, GoService $go): JsonResponse
    {
        return response()->json(['data' => $go->overview($request->user())]);
    }
}
