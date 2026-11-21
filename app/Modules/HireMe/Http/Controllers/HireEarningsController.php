<?php

namespace App\Modules\HireMe\Http\Controllers;

use App\Modules\HireMe\Services\HireEarningsService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class HireEarningsController extends Controller
{
    public function show(Request $request, HireEarningsService $earnings): JsonResponse
    {
        return response()->json([
            'data' => $earnings->summary($request->user()),
        ]);
    }
}
