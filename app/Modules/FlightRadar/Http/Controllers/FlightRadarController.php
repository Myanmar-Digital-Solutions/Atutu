<?php

namespace App\Modules\FlightRadar\Http\Controllers;

use App\Modules\FlightRadar\Services\OpenSkyService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class FlightRadarController extends Controller
{
    public function __construct(private readonly OpenSkyService $radar) {}

    public function meta(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'zone' => ['nullable', 'string', Rule::in(array_keys($this->radar->zones()))],
        ]);

        return response()->json($this->radar->meta($validated['zone'] ?? null));
    }

    public function show(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'zone' => ['nullable', 'string', Rule::in(array_keys($this->radar->zones()))],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'radius_km' => ['nullable', 'integer', 'min:5', 'max:'.(int) config('flight_radar.max_radius_km', 200)],
        ]);

        $snapshot = $this->radar->snapshot($validated);

        if (($snapshot['source'] ?? null) === 'error') {
            return response()->json([
                'message' => $snapshot['message'] ?? 'Aircraft positions are temporarily unavailable.',
                'notice' => $snapshot['notice'] ?? null,
                'budget' => $snapshot['budget'] ?? null,
            ], 503);
        }

        return response()->json($snapshot);
    }
}
