<?php

namespace App\Modules\Trade\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Trade\Http\Resources\TradeSampleRequestResource;
use App\Modules\Trade\Models\TradeProduct;
use App\Modules\Trade\Models\TradeSampleRequest;
use App\Modules\Trade\Services\SampleService;
use App\Modules\Trade\Services\TradeAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TradeSampleController extends Controller
{
    public function __construct(
        private readonly SampleService $samples,
        private readonly TradeAccessService $access,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(TradeSampleRequest::STATUSES)],
            'organization_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $samples = $this->samples->paginate($request->user(), $validated);

        return $this->paginated($request, $samples);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'organization_id' => ['nullable', 'integer', 'min:1'],
            'product_id' => ['required', 'integer', 'min:1'],
            'quantity' => ['required', 'integer', 'min:1'],
            'unit' => ['nullable', 'string', 'max:20'],
            'title' => ['nullable', 'string', 'max:180'],
            'shipping_address' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $buyer = $this->access->resolveOrganization($request->user(), $validated['organization_id'] ?? null);

        abort_unless($this->access->canBuy($request->user(), $buyer), 403, 'Your organization role cannot request samples.');

        $product = TradeProduct::query()->findOrFail($validated['product_id']);

        $sample = $this->samples->request($request->user(), $buyer, $product, $validated);

        return response()->json([
            'data' => (new TradeSampleRequestResource($sample))->resolve($request),
        ], 201);
    }

    public function show(Request $request, TradeSampleRequest $sample): JsonResponse
    {
        $this->samples->assertCanView($request->user(), $sample);

        $sample->load(['buyerOrg', 'supplierOrg', 'product']);

        return response()->json([
            'data' => (new TradeSampleRequestResource($sample))->resolve($request),
        ]);
    }

    public function decide(Request $request, TradeSampleRequest $sample): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in([TradeSampleRequest::STATUS_APPROVED, TradeSampleRequest::STATUS_REJECTED])],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $updated = $this->samples->decide($request->user(), $sample, $validated['status'], $validated['note'] ?? null);

        return response()->json([
            'data' => (new TradeSampleRequestResource($updated))->resolve($request),
        ]);
    }

    public function ship(Request $request, TradeSampleRequest $sample): JsonResponse
    {
        $validated = $request->validate([
            'carrier' => ['nullable', 'string', 'max:120'],
            'tracking_number' => ['nullable', 'string', 'max:120'],
        ]);

        $updated = $this->samples->ship(
            $request->user(),
            $sample,
            $validated['carrier'] ?? null,
            $validated['tracking_number'] ?? null,
        );

        return response()->json([
            'data' => (new TradeSampleRequestResource($updated))->resolve($request),
        ]);
    }

    public function deliver(Request $request, TradeSampleRequest $sample): JsonResponse
    {
        $updated = $this->samples->deliver($request->user(), $sample);

        return response()->json([
            'data' => (new TradeSampleRequestResource($updated))->resolve($request),
        ]);
    }

    public function accept(Request $request, TradeSampleRequest $sample): JsonResponse
    {
        $updated = $this->samples->accept($request->user(), $sample);

        return response()->json([
            'data' => (new TradeSampleRequestResource($updated))->resolve($request),
        ]);
    }

    public function cancel(Request $request, TradeSampleRequest $sample): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $updated = $this->samples->cancel($request->user(), $sample, $validated['reason'] ?? null);

        return response()->json([
            'data' => (new TradeSampleRequestResource($updated))->resolve($request),
        ]);
    }

    private function paginated(Request $request, $paginator): JsonResponse
    {
        return response()->json([
            'data' => TradeSampleRequestResource::collection($paginator->items())->resolve($request),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }
}
