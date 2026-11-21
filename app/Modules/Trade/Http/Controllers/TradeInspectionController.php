<?php

namespace App\Modules\Trade\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Trade\Http\Resources\TradeInspectionProviderResource;
use App\Modules\Trade\Http\Resources\TradeInspectionResource;
use App\Modules\Trade\Models\TradeInspection;
use App\Modules\Trade\Models\TradeInspectionProvider;
use App\Modules\Trade\Models\TradeOrder;
use App\Modules\Trade\Services\InspectionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TradeInspectionController extends Controller
{
    public function __construct(private readonly InspectionService $inspections) {}

    public function providers(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'country_code' => ['nullable', 'string', 'size:2'],
        ]);

        return response()->json([
            'data' => TradeInspectionProviderResource::collection(
                $this->inspections->providers($validated['country_code'] ?? null),
            )->resolve($request),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(TradeInspection::STATUSES)],
            'order_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $inspections = $this->inspections->paginate($request->user(), $validated);

        return response()->json([
            'data' => TradeInspectionResource::collection($inspections->items())->resolve($request),
            'meta' => [
                'current_page' => $inspections->currentPage(),
                'last_page' => $inspections->lastPage(),
                'per_page' => $inspections->perPage(),
                'total' => $inspections->total(),
            ],
        ]);
    }

    public function store(Request $request, TradeOrder $order): JsonResponse
    {
        $validated = $request->validate([
            'provider_id' => ['required', 'integer', 'min:1'],
            'scope' => ['required', 'string', 'max:1000'],
            'scheduled_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $provider = TradeInspectionProvider::query()->findOrFail($validated['provider_id']);

        $inspection = $this->inspections->request($request->user(), $order, $provider, $validated);

        return response()->json([
            'data' => (new TradeInspectionResource($inspection))->resolve($request),
        ], 201);
    }

    public function show(Request $request, TradeInspection $inspection): JsonResponse
    {
        $this->inspections->assertCanView($request->user(), $inspection);

        $inspection->load(['order', 'provider.organization', 'reportDocument']);

        return response()->json([
            'data' => (new TradeInspectionResource($inspection))->resolve($request),
        ]);
    }

    public function schedule(Request $request, TradeInspection $inspection): JsonResponse
    {
        $validated = $request->validate([
            'scheduled_at' => ['required', 'date'],
        ]);

        $updated = $this->inspections->schedule($request->user(), $inspection, $validated['scheduled_at']);

        return response()->json([
            'data' => (new TradeInspectionResource($updated))->resolve($request),
        ]);
    }

    public function start(Request $request, TradeInspection $inspection): JsonResponse
    {
        $updated = $this->inspections->start($request->user(), $inspection);

        return response()->json([
            'data' => (new TradeInspectionResource($updated))->resolve($request),
        ]);
    }

    public function complete(Request $request, TradeInspection $inspection): JsonResponse
    {
        $validated = $request->validate([
            'result' => ['required', Rule::in(TradeInspection::RESULTS)],
            'notes' => ['nullable', 'string', 'max:2000'],
            'report_document_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $updated = $this->inspections->complete($request->user(), $inspection, $validated);

        return response()->json([
            'data' => (new TradeInspectionResource($updated))->resolve($request),
        ]);
    }

    public function cancel(Request $request, TradeInspection $inspection): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $updated = $this->inspections->cancel($request->user(), $inspection, $validated['reason'] ?? null);

        return response()->json([
            'data' => (new TradeInspectionResource($updated))->resolve($request),
        ]);
    }
}
