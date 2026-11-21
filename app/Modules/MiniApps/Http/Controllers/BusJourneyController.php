<?php

namespace App\Modules\MiniApps\Http\Controllers;

use App\Modules\MiniApps\Services\BusJourneyPlanner;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BusJourneyController extends Controller
{
    public function __construct(private readonly BusJourneyPlanner $planner) {}

    public function stops(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:80'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:30'],
        ]);

        return response()->json([
            'data' => $this->planner->stops(
                trim((string) ($validated['q'] ?? '')),
                (int) ($validated['limit'] ?? 12),
            ),
        ]);
    }

    public function network(): JsonResponse
    {
        return response()->json(['data' => $this->planner->network()]);
    }

    public function directory(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:80'],
        ]);

        return response()->json([
            'data' => $this->planner->directory(trim((string) ($validated['q'] ?? ''))),
        ]);
    }

    public function popular(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:20'],
        ]);

        return response()->json([
            'data' => $this->planner->popular((int) ($validated['limit'] ?? 8)),
        ]);
    }

    public function nearby(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
            'radius' => ['nullable', 'numeric', 'min:0.1', 'max:20'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:30'],
        ]);

        return response()->json([
            'data' => $this->planner->nearby(
                (float) $validated['lat'],
                (float) $validated['lng'],
                (float) ($validated['radius'] ?? 2),
                (int) ($validated['limit'] ?? 8),
            ),
        ]);
    }

    public function showStop(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
        ]);

        $name = trim($validated['name']);
        $data = $this->planner->stop($name);

        abort_if($data === null, 404, "We could not match “{$name}” to a YBS stop.");

        return response()->json(['data' => $data]);
    }

    public function plan(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'from' => ['nullable', 'string', 'max:80', 'required_without:lat'],
            'to' => ['required', 'string', 'max:80', 'different:from'],
            'time' => ['nullable', 'date_format:H:i'],
            'lat' => ['nullable', 'numeric', 'between:-90,90', 'required_with:lng'],
            'lng' => ['nullable', 'numeric', 'between:-180,180', 'required_with:lat'],
            'radius' => ['nullable', 'numeric', 'min:0.2', 'max:10'],
        ]);

        $to = trim((string) $validated['to']);
        $time = $validated['time'] ?? null;
        $fromLabel = isset($validated['from']) ? trim((string) $validated['from']) : null;

        if (isset($validated['lat'], $validated['lng'])) {
            return response()->json([
                'data' => $this->planner->planFromPoint(
                    (float) $validated['lat'],
                    (float) $validated['lng'],
                    $to,
                    $time,
                    (float) ($validated['radius'] ?? 2),
                    $fromLabel,
                ),
            ]);
        }

        return response()->json([
            'data' => $this->planner->plan($fromLabel ?? '', $to, $time),
        ]);
    }
}
