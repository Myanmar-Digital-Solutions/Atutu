<?php

namespace App\Modules\Taxi\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Taxi\Models\TaxiRide;
use App\Modules\Taxi\Models\TaxiRideIssue;
use App\Modules\Taxi\Services\TaxiIssueService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TaxiIssueController extends Controller
{
    public function index(Request $request, TaxiIssueService $issues): JsonResponse
    {
        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json([
            'types' => TaxiRideIssue::TYPES,
            'data' => $issues->forUser($request->user(), (int) ($validated['limit'] ?? 30))
                ->map(fn (TaxiRideIssue $issue) => $issues->payload($issue))
                ->values()
                ->all(),
        ]);
    }

    public function store(Request $request, TaxiIssueService $issues): JsonResponse
    {
        $request->merge(['ride_id' => $request->route('ride') ?? $request->input('ride_id')]);

        $validated = $request->validate([
            'ride_id' => ['required', 'integer', 'exists:taxi_rides,id'],
            'type' => ['required', Rule::in(TaxiRideIssue::TYPES)],
            'subject' => ['required', 'string', 'min:3', 'max:120'],
            'description' => ['required', 'string', 'min:10', 'max:2000'],
        ]);

        $ride = TaxiRide::query()
            ->with(['driver', 'rider'])
            ->findOrFail($validated['ride_id']);

        $issue = $issues->create($request->user(), $ride, $validated);

        return response()->json(['issue' => $issues->payload($issue)], 201);
    }
}
