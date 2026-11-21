<?php

namespace App\Modules\Mingalarpar\Http\Controllers;

use App\Modules\Mingalarpar\Http\Resources\MarketMerchantResource;
use App\Modules\Mingalarpar\Services\MarketMemberService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MarketSavingsController extends Controller
{
    public function index(Request $request, MarketMemberService $members): JsonResponse
    {
        $data = $members->savings($request->user());

        return response()->json([
            'data' => [
                'lifetime_saved' => $data['lifetime_saved'],
                'month_saved' => $data['month_saved'],
                'completed_redemptions' => $data['completed_redemptions'],
                'currency' => (string) config('mingalarpar.currency', 'MMK'),
                'top_merchants' => array_map(fn (array $row) => [
                    'merchant' => $row['merchant'] === null
                        ? null
                        : (new MarketMerchantResource($row['merchant']))->resolve($request),
                    'saved' => $row['saved'],
                    'redemptions' => $row['redemptions'],
                ], $data['top_merchants']),
                'monthly' => $data['monthly'],
                'by_category' => $data['by_category'],
                'recent' => $data['recent'],
            ],
        ]);
    }
}
