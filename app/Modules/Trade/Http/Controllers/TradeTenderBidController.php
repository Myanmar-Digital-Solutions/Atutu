<?php

namespace App\Modules\Trade\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Trade\Http\Resources\TradeTenderBidResource;
use App\Modules\Trade\Models\TradeTender;
use App\Modules\Trade\Models\TradeTenderBid;
use App\Modules\Trade\Services\BidService;
use App\Modules\Trade\Services\TradeAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TradeTenderBidController extends Controller
{
    public function __construct(
        private readonly TradeAccessService $access,
        private readonly BidService $bids,
    ) {}

    public function show(Request $request, TradeTenderBid $bid): JsonResponse
    {
        $bid->loadMissing('tender');
        $this->assertCanView($request, $bid);

        return response()->json([
            'data' => (new TradeTenderBidResource($this->loadForResponse($bid)))->resolve($request),
        ]);
    }

    public function store(Request $request, TradeTender $tender): JsonResponse
    {
        $validated = $this->validateBid($request);

        $organization = $this->access->resolveOrganization($request->user(), (int) $validated['organization_id']);
        $bid = $this->bids->create($request->user(), $organization, $tender, $validated);

        return response()->json([
            'data' => (new TradeTenderBidResource($bid))->resolve($request),
        ], 201);
    }

    public function update(Request $request, TradeTenderBid $bid): JsonResponse
    {
        $validated = $this->validateBid($request, true);

        $bid = $this->bids->update($request->user(), $bid, $validated);

        return response()->json([
            'data' => (new TradeTenderBidResource($bid))->resolve($request),
        ]);
    }

    public function submit(Request $request, TradeTenderBid $bid): JsonResponse
    {
        $bid = $this->bids->submit($request->user(), $bid);

        return response()->json([
            'data' => (new TradeTenderBidResource($bid))->resolve($request),
        ]);
    }

    public function withdraw(Request $request, TradeTenderBid $bid): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $bid = $this->bids->withdraw($request->user(), $bid, $validated['reason'] ?? null);

        return response()->json([
            'data' => (new TradeTenderBidResource($bid))->resolve($request),
        ]);
    }

    public function bond(Request $request, TradeTenderBid $bid): JsonResponse
    {
        $bid = $this->bids->recordBond($request->user(), $bid);

        return response()->json([
            'data' => (new TradeTenderBidResource($bid))->resolve($request),
        ]);
    }

    private function assertCanView(Request $request, TradeTenderBid $bid): void
    {
        $user = $request->user();
        $supplier = $this->access->memberForOrg($user, (int) $bid->supplier_org_id);

        if ($supplier !== null) {
            return;
        }

        if ($this->access->canViewTenderBids($user, $bid->tender) && $bid->tender->isOpened()) {
            return;
        }

        abort(403, 'Bids are sealed until the tender is opened.');
    }

    private function loadForResponse(TradeTenderBid $bid): TradeTenderBid
    {
        return $bid->load(['items.lot', 'supplierOrg', 'tender', 'evaluations']);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateBid(Request $request, bool $updating = false): array
    {
        return $request->validate([
            'organization_id' => [$updating ? 'sometimes' : 'required', 'integer', 'min:1', 'exists:trade_organizations,id'],
            'items' => [$updating ? 'sometimes' : 'required', 'array', 'min:1'],
            'items.*.lot_id' => ['required', 'integer', 'min:1'],
            'items.*.quantity' => ['nullable', 'integer', 'min:1'],
            'items.*.unit_price' => ['required', 'integer', 'min:1'],
            'items.*.lead_time_days' => ['nullable', 'integer', 'min:0'],
            'items.*.specs' => ['nullable', 'array'],
            'lead_time_days' => ['nullable', 'integer', 'min:0'],
            'validity_days' => ['nullable', 'integer', 'min:0'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
    }
}
