<?php

namespace App\Modules\Trade\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Trade\Http\Resources\TradeDisputeResource;
use App\Modules\Trade\Models\TradeDispute;
use App\Modules\Trade\Models\TradeDisputeEvidence;
use App\Modules\Trade\Models\TradeOrder;
use App\Modules\Trade\Services\DisputeService;
use App\Modules\Trade\Services\TradeAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TradeDisputeController extends Controller
{
    public function __construct(
        private readonly TradeAccessService $access,
        private readonly DisputeService $disputes,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $userId = (int) $request->user()->id;
        $organizationIds = $this->access->organizations($request->user())->pluck('id')->map(fn ($id) => (int) $id);

        $validated = $request->validate([
            'status' => ['nullable', Rule::in([
                ...TradeDispute::OPEN_STATUSES,
                TradeDispute::STATUS_RESOLVED_REFUND,
                TradeDispute::STATUS_RESOLVED_RELEASE,
                TradeDispute::STATUS_RESOLVED_SPLIT,
                TradeDispute::STATUS_CLOSED,
                TradeDispute::STATUS_CANCELLED,
            ])],
            'limit' => ['nullable', 'integer', 'min:1', 'max:60'],
        ]);

        $visibleOrders = TradeOrder::query()
            ->select('id')
            ->when(! $this->access->isAdmin($request->user()), function ($query) use ($userId, $organizationIds): void {
                $query->where(function ($inner) use ($userId, $organizationIds): void {
                    $inner->where('buyer_user_id', $userId)
                        ->orWhere('seller_user_id', $userId);

                    if ($organizationIds->isNotEmpty()) {
                        $inner->orWhereIn('buyer_org_id', $organizationIds->all())
                            ->orWhereIn('seller_org_id', $organizationIds->all());
                    }
                });
            });

        $query = TradeDispute::query()
            ->with(['order', 'evidence'])
            ->whereIn('order_id', $visibleOrders)
            ->when(isset($validated['status']), fn ($query) => $query->where('status', $validated['status']))
            ->latest('id');

        $paginator = $query->paginate((int) ($validated['limit'] ?? config('atutu.trades.list_limit', 30)));

        return response()->json([
            'data' => TradeDisputeResource::collection($paginator->items())->resolve($request),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function show(Request $request, TradeDispute $dispute): JsonResponse
    {
        $this->access->assertCanViewDispute($request->user(), $dispute);

        return response()->json([
            'data' => (new TradeDisputeResource($dispute->load(['order', 'evidence'])))->resolve($request),
        ]);
    }

    public function open(Request $request, TradeOrder $order): JsonResponse
    {
        $validated = $request->validate([
            'reason_code' => ['nullable', Rule::in(TradeDispute::REASONS)],
            'description' => ['nullable', 'string', 'max:10000'],
            'claimed_amount' => ['nullable', 'integer', 'min:1'],
        ]);

        $dispute = $this->disputes->open($request->user(), $order, $validated);

        return response()->json([
            'data' => (new TradeDisputeResource($dispute->load(['order', 'evidence'])))->resolve($request),
        ], 201);
    }

    public function addEvidence(Request $request, TradeDispute $dispute): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['nullable', Rule::in(TradeDisputeEvidence::TYPES)],
            'body' => ['nullable', 'string', 'max:10000'],
            'file_path' => ['nullable', 'string', 'max:500', 'regex:/^(?!.*\.\.)[A-Za-z0-9][A-Za-z0-9_.\/-]*$/'],
        ]);

        $evidence = $this->disputes->addEvidence($request->user(), $dispute, $validated);

        return response()->json([
            'data' => [
                'id' => $evidence->id,
                'dispute_id' => $evidence->dispute_id,
                'type' => $evidence->type,
                'body' => $evidence->body,
                'file_path' => $evidence->file_path,
                'created_at' => optional($evidence->created_at)->toIso8601String(),
            ],
        ], 201);
    }

    public function resolve(Request $request, TradeDispute $dispute): JsonResponse
    {
        $validated = $request->validate([
            'resolution' => ['required', Rule::in(TradeDispute::RESOLUTIONS)],
            'resolution_note' => ['nullable', 'string', 'max:5000'],
            'refund_amount' => ['nullable', 'integer', 'min:1'],
        ]);

        $dispute = $this->disputes->resolve($request->user(), $dispute, $validated);

        return response()->json([
            'data' => (new TradeDisputeResource($dispute->load(['order', 'evidence'])))->resolve($request),
        ]);
    }

    public function cancel(Request $request, TradeDispute $dispute): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $dispute = $this->disputes->cancel($request->user(), $dispute, $validated['reason'] ?? null);

        return response()->json([
            'data' => (new TradeDisputeResource($dispute->load(['order', 'evidence'])))->resolve($request),
        ]);
    }
}
