<?php

namespace App\Modules\Shop\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Services\ShopAccountService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ShopAccountController extends Controller
{
    public function __construct(private readonly ShopAccountService $accounts) {}

    public function __invoke(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->accounts->summary($request->user(), $request),
        ]);
    }
}
