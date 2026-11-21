<?php

namespace App\Modules\Taxi\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Taxi\Services\TaxiPromotionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TaxiPromotionController extends Controller
{
    public function index(Request $request, TaxiPromotionService $promotions): JsonResponse
    {
        return response()->json([
            'enabled' => (bool) config('atutu.taxi.promotions.enabled', true),
            'data' => $promotions->available($request->user()),
        ]);
    }

    public function validateCode(Request $request, TaxiPromotionService $promotions): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'min:2', 'max:40'],
            'vehicle_type_id' => ['nullable', 'integer', 'exists:taxi_vehicle_types,id'],
            'subtotal_fare' => ['nullable', 'integer', 'min:0', 'max:10000000'],
        ]);

        $preview = $promotions->preview(
            $request->user(),
            (string) $validated['code'],
            isset($validated['vehicle_type_id']) ? (int) $validated['vehicle_type_id'] : null,
            (int) ($validated['subtotal_fare'] ?? 0),
        );

        return response()->json([
            'valid' => true,
            'promotion' => $promotions->payload($preview['promotion']),
            'discount' => $preview['discount'],
        ]);
    }
}
