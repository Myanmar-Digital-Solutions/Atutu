<?php

namespace App\Modules\Taxi\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Taxi\Services\TaxiInsightsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TaxiInsightsController extends Controller
{
    public function demand(Request $request, TaxiInsightsService $insights): JsonResponse
    {
        $validated = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'radius_km' => ['nullable', 'numeric', 'min:1', 'max:20'],
            'hours' => ['nullable', 'integer', 'min:1', 'max:24'],
            'vehicle_type_id' => ['nullable', 'integer', 'exists:taxi_vehicle_types,id'],
        ]);

        return response()->json([
            'demand' => $insights->demand(
                $request->user(),
                (float) $validated['latitude'],
                (float) $validated['longitude'],
                isset($validated['radius_km']) ? (float) $validated['radius_km'] : null,
                isset($validated['hours']) ? (int) $validated['hours'] : null,
                isset($validated['vehicle_type_id']) ? (int) $validated['vehicle_type_id'] : null,
            ),
        ]);
    }
}
