<?php

namespace App\Modules\Weather\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Weather\Services\DisasterReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WeatherController extends Controller
{
    public function show(Request $request, DisasterReportService $disasters): JsonResponse
    {
        $validated = $request->validate([
            'city' => ['nullable', 'string', 'max:40'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
        ]);

        try {
            $data = isset($validated['latitude'], $validated['longitude'])
                ? $disasters->forCoordinates((float) $validated['latitude'], (float) $validated['longitude'])
                : $disasters->forCity((string) ($validated['city'] ?? config('weather.default_city')));
        } catch (\Throwable $exception) {
            report($exception);

            return response()->json([
                'message' => 'Disaster alert data is temporarily unavailable. Please try again shortly.',
            ], 503);
        }

        return response()->json($data);
    }
}
