<?php

namespace App\Modules\Trade\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Trade\Http\Resources\TradeListingResource;
use App\Modules\Trade\Http\Resources\TradeRfqResource;
use App\Modules\Trade\Models\TradeListing;
use App\Modules\Trade\Models\TradeOrganizationMember;
use App\Modules\Trade\Services\LeadService;
use App\Modules\Trade\Services\TradeAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TradeLeadController extends Controller
{
    public function __construct(
        private readonly TradeAccessService $access,
        private readonly LeadService $leads,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'lead_type' => ['nullable', Rule::in(TradeListing::LEAD_TYPES)],
            'category' => ['nullable', 'string', 'max:40'],
            'location' => ['nullable', 'string', 'max:120'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:60'],
        ]);

        $paginator = $this->leads->browse($validated);

        return response()->json([
            'data' => TradeListingResource::collection($paginator->items())->resolve($request),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function convert(Request $request, TradeListing $listing): JsonResponse
    {
        $validated = $request->validate([
            'organization_id' => ['required', 'integer', 'min:1', 'exists:trade_organizations,id'],
            'inquiry_id' => ['nullable', 'integer', 'min:1'],
            'title' => ['nullable', 'string', 'max:180'],
            'description' => ['nullable', 'string', 'max:20000'],
            'quantity' => ['nullable', 'integer', 'min:1'],
            'destination_country' => ['nullable', 'string', 'size:2'],
            'destination_city' => ['nullable', 'string', 'max:120'],
            'visibility' => ['nullable', Rule::in(['public', 'invited'])],
            'publish' => ['nullable', 'boolean'],
        ]);

        $organization = $this->access->resolveOrganization($request->user(), (int) $validated['organization_id']);
        $this->access->requireRole($request->user(), $organization, [
            TradeOrganizationMember::ROLE_OWNER,
            TradeOrganizationMember::ROLE_ADMIN,
            TradeOrganizationMember::ROLE_PROCUREMENT,
        ]);

        $rfq = $this->leads->convertToRfq($request->user(), $listing, $organization, $validated);
        $rfq->load(['buyerOrg.supplierProfile', 'buyer', 'items', 'categoryRef']);

        return response()->json([
            'data' => (new TradeRfqResource($rfq))->resolve($request),
        ], 201);
    }
}
