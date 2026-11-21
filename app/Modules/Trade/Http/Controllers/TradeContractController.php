<?php

namespace App\Modules\Trade\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Trade\Http\Resources\TradeContractResource;
use App\Modules\Trade\Models\TradeContract;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Services\ContractService;
use App\Modules\Trade\Services\TradeAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TradeContractController extends Controller
{
    private const TYPES = [
        TradeContract::TYPE_SALES,
        TradeContract::TYPE_FRAMEWORK,
    ];

    public function __construct(
        private readonly TradeAccessService $access,
        private readonly ContractService $contracts,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $organizationIds = $this->access->organizations($request->user())->pluck('id')->map(fn ($id) => (int) $id);

        $validated = $request->validate([
            'status' => ['nullable', Rule::in([
                TradeContract::STATUS_DRAFT,
                TradeContract::STATUS_PENDING_SIGNATURE,
                TradeContract::STATUS_ACTIVE,
                TradeContract::STATUS_AMENDED,
                TradeContract::STATUS_COMPLETED,
                TradeContract::STATUS_TERMINATED,
            ])],
            'limit' => ['nullable', 'integer', 'min:1', 'max:60'],
        ]);

        $query = TradeContract::query()
            ->with(['buyerOrg', 'sellerOrg'])
            ->when(! $this->access->isAdmin($request->user()), function ($query) use ($request, $organizationIds): void {
                $query->where(function ($inner) use ($request, $organizationIds): void {
                    $inner->where('created_by', $request->user()->id);

                    if ($organizationIds->isNotEmpty()) {
                        $inner->orWhereIn('buyer_org_id', $organizationIds->all())
                            ->orWhereIn('seller_org_id', $organizationIds->all());
                    }
                });
            })
            ->when(isset($validated['status']), fn ($query) => $query->where('status', $validated['status']))
            ->latest('id');

        $paginator = $query->paginate((int) ($validated['limit'] ?? config('atutu.trades.list_limit', 30)));

        return response()->json([
            'data' => TradeContractResource::collection($paginator->items())->resolve($request),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function show(Request $request, TradeContract $contract): JsonResponse
    {
        $this->access->assertCanViewContract($request->user(), $contract);

        return response()->json([
            'data' => (new TradeContractResource($contract->load(['buyerOrg', 'sellerOrg'])))->resolve($request),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'buyer_org_id' => ['required', 'integer', 'min:1', 'exists:trade_organizations,id'],
            'seller_org_id' => ['required', 'integer', 'min:1', 'exists:trade_organizations,id', 'different:buyer_org_id'],
            'type' => ['nullable', Rule::in(self::TYPES)],
            'currency' => ['nullable', 'string', 'size:3'],
            'currency_exponent' => ['nullable', 'integer', 'min:0', 'max:4'],
            'value' => ['nullable', 'integer', 'min:0'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
            'terms' => ['nullable', 'string', 'max:20000'],
        ]);

        $buyer = TradeOrganization::query()->findOrFail((int) $validated['buyer_org_id']);
        $seller = TradeOrganization::query()->findOrFail((int) $validated['seller_org_id']);

        if (! $this->access->isAdmin($request->user()) && ! $this->access->canManage($request->user(), $buyer)) {
            throw ValidationException::withMessages([
                'buyer_org_id' => ['Only a manager of the buying organization can create contracts.'],
            ]);
        }

        $contract = $this->contracts->create($request->user(), $buyer, $seller, $validated);

        return response()->json([
            'data' => (new TradeContractResource($contract->load(['buyerOrg', 'sellerOrg'])))->resolve($request),
        ], 201);
    }

    public function sign(Request $request, TradeContract $contract): JsonResponse
    {
        $validated = $request->validate([
            'signer_name' => ['nullable', 'string', 'max:160'],
        ]);

        $contract = $this->contracts->sign($request->user(), $contract, $validated['signer_name'] ?? null);

        return response()->json([
            'data' => (new TradeContractResource($contract->load(['buyerOrg', 'sellerOrg'])))->resolve($request),
        ]);
    }

    public function terminate(Request $request, TradeContract $contract): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $contract = $this->contracts->terminate($request->user(), $contract, $validated['reason'] ?? null);

        return response()->json([
            'data' => (new TradeContractResource($contract->load(['buyerOrg', 'sellerOrg'])))->resolve($request),
        ]);
    }
}
