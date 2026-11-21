<?php

namespace App\Modules\Trade\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Trade\Http\Resources\TradeG2gAgreementResource;
use App\Modules\Trade\Http\Resources\TradeOrderResource;
use App\Modules\Trade\Models\TradeG2gAgreement;
use App\Modules\Trade\Services\G2gAgreementService;
use App\Modules\Trade\Services\TradeAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TradeG2gAgreementController extends Controller
{
    public function __construct(
        private readonly TradeAccessService $access,
        private readonly G2gAgreementService $agreements,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $organizationIds = $this->access->organizations($request->user())->pluck('id')->map(fn ($id) => (int) $id);

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(TradeG2gAgreement::STATUSES)],
            'role' => ['nullable', Rule::in(['buying', 'selling'])],
            'limit' => ['nullable', 'integer', 'min:1', 'max:60'],
        ]);

        $query = TradeG2gAgreement::query()
            ->with(['buyerAgency', 'sellerAgency', 'contract'])
            ->withCount('orders')
            ->when(($validated['role'] ?? null) === 'buying', fn ($query) => $query->whereIn('buyer_agency_org_id', $organizationIds->all()))
            ->when(($validated['role'] ?? null) === 'selling', fn ($query) => $query->whereIn('seller_agency_org_id', $organizationIds->all()))
            ->when(! isset($validated['role']), fn ($query) => $query->where(function ($inner) use ($organizationIds): void {
                $inner->whereIn('buyer_agency_org_id', $organizationIds->all())
                    ->orWhereIn('seller_agency_org_id', $organizationIds->all());
            }))
            ->when(isset($validated['status']), fn ($query) => $query->where('status', $validated['status']))
            ->latest('id');

        $paginator = $query->paginate((int) ($validated['limit'] ?? config('atutu.trades.list_limit', 30)));

        return response()->json([
            'data' => TradeG2gAgreementResource::collection($paginator->items())->resolve($request),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'organization_id' => ['required', 'integer', 'min:1', 'exists:trade_organizations,id'],
            'seller_agency_org_id' => ['required', 'integer', 'min:1', 'exists:trade_organizations,id'],
            'title' => ['required', 'string', 'max:200'],
            'description' => ['nullable', 'string'],
            'ceiling_amount' => ['required', 'integer', 'min:1'],
            'currency' => ['nullable', 'string', 'size:3'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['required', 'date'],
        ]);

        $buyer = $this->access->resolveOrganization($request->user(), (int) $validated['organization_id']);
        $agreement = $this->agreements->create($request->user(), $buyer, $validated);

        return response()->json([
            'data' => (new TradeG2gAgreementResource($agreement))->resolve($request),
        ], 201);
    }

    public function show(Request $request, TradeG2gAgreement $agreement): JsonResponse
    {
        $this->access->assertCanViewG2gAgreement($request->user(), $agreement);

        $agreement->load(['buyerAgency', 'sellerAgency', 'contract'])->loadCount('orders');

        return response()->json([
            'data' => (new TradeG2gAgreementResource($agreement))->resolve($request),
        ]);
    }

    public function approve(Request $request, TradeG2gAgreement $agreement): JsonResponse
    {
        $agreement = $this->agreements->approve($request->user(), $agreement);

        return $this->respond($request, $agreement);
    }

    public function suspend(Request $request, TradeG2gAgreement $agreement): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $agreement = $this->agreements->suspend($request->user(), $agreement, $validated['reason'] ?? null);

        return $this->respond($request, $agreement);
    }

    public function resume(Request $request, TradeG2gAgreement $agreement): JsonResponse
    {
        $agreement = $this->agreements->resume($request->user(), $agreement);

        return $this->respond($request, $agreement);
    }

    public function terminate(Request $request, TradeG2gAgreement $agreement): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $agreement = $this->agreements->terminate($request->user(), $agreement, $validated['reason']);

        return $this->respond($request, $agreement);
    }

    public function drawDown(Request $request, TradeG2gAgreement $agreement): JsonResponse
    {
        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.name' => ['required', 'string', 'max:180'],
            'items.*.description' => ['nullable', 'string'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.unit' => ['nullable', 'string', 'max:30'],
            'items.*.unit_price' => ['required', 'integer', 'min:1'],
            'items.*.specs' => ['nullable', 'array'],
            'destination_country' => ['nullable', 'string', 'size:2'],
            'destination_city' => ['nullable', 'string', 'max:120'],
            'destination_address' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $order = $this->agreements->drawDown($request->user(), $agreement, $validated);

        return response()->json([
            'data' => (new TradeOrderResource($order))->resolve($request),
        ], 201);
    }

    private function respond(Request $request, TradeG2gAgreement $agreement): JsonResponse
    {
        $agreement->load(['buyerAgency', 'sellerAgency', 'contract'])->loadCount('orders');

        return response()->json([
            'data' => (new TradeG2gAgreementResource($agreement))->resolve($request),
        ]);
    }
}
