<?php

namespace App\Modules\Trade\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Trade\Http\Resources\TradeQuoteResource;
use App\Modules\Trade\Http\Resources\TradeRfqResource;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeOrganizationMember;
use App\Modules\Trade\Models\TradeQuote;
use App\Modules\Trade\Models\TradeRfq;
use App\Modules\Trade\Models\TradeRfqInvite;
use App\Modules\Trade\Services\RfqService;
use App\Modules\Trade\Services\TradeAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TradeRfqController extends Controller
{
    public function __construct(
        private readonly TradeAccessService $access,
        private readonly RfqService $rfqs,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', 'string', 'max:40'],
            'sort' => ['nullable', Rule::in(['newest', 'deadline'])],
            'limit' => ['nullable', 'integer', 'min:1', 'max:60'],
        ]);

        $query = TradeRfq::query()
            ->visible()
            ->with(['buyerOrg.supplierProfile', 'buyer', 'categoryRef'])
            ->withCount(['quotes', 'invites'])
            ->when(! empty($validated['q']), function ($query) use ($validated): void {
                $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], trim((string) $validated['q'])).'%';
                $query->where(fn ($inner) => $inner
                    ->where('title', 'like', $term)
                    ->orWhere('description', 'like', $term));
            })
            ->when(! empty($validated['category']), fn ($query) => $query->where('category', $validated['category']));

        if (($validated['sort'] ?? 'newest') === 'deadline') {
            $query->orderBy('deadline_at');
        } else {
            $query->latest('id');
        }

        return $this->paginated($request, $query->paginate((int) ($validated['limit'] ?? config('atutu.trades.list_limit', 30))));
    }

    public function mine(Request $request): JsonResponse
    {
        $organizationIds = $this->access->organizations($request->user())->pluck('id')->map(fn ($id) => (int) $id);

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(TradeRfq::STATUSES)],
            'limit' => ['nullable', 'integer', 'min:1', 'max:60'],
        ]);

        $query = TradeRfq::query()
            ->where(function ($query) use ($request, $organizationIds): void {
                $query->where('buyer_user_id', $request->user()->id);

                if ($organizationIds->isNotEmpty()) {
                    $query->orWhereIn('buyer_org_id', $organizationIds->all());
                }
            })
            ->with(['buyerOrg.supplierProfile', 'buyer', 'categoryRef'])
            ->withCount(['quotes', 'invites'])
            ->when(isset($validated['status']), fn ($query) => $query->where('status', $validated['status']))
            ->latest('id');

        return $this->paginated($request, $query->paginate((int) ($validated['limit'] ?? config('atutu.trades.list_limit', 30))));
    }

    public function invited(Request $request): JsonResponse
    {
        $organizationIds = $this->access->organizations($request->user())->pluck('id')->map(fn ($id) => (int) $id);

        if ($organizationIds->isEmpty()) {
            return response()->json(['data' => [], 'meta' => ['current_page' => 1, 'last_page' => 1, 'per_page' => 0, 'total' => 0]]);
        }

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(TradeRfqInvite::STATUSES)],
            'limit' => ['nullable', 'integer', 'min:1', 'max:60'],
        ]);

        $query = TradeRfq::query()
            ->whereHas('invites', function ($query) use ($organizationIds, $validated): void {
                $query->whereIn('supplier_org_id', $organizationIds->all());

                if (isset($validated['status'])) {
                    $query->where('status', $validated['status']);
                }
            })
            ->with(['buyerOrg.supplierProfile', 'buyer', 'categoryRef'])
            ->withCount(['quotes', 'invites'])
            ->latest('id');

        $paginator = $query->paginate((int) ($validated['limit'] ?? config('atutu.trades.list_limit', 30)));

        $paginator->getCollection()->each(fn (TradeRfq $rfq) => $rfq->setAttribute('viewer_invited', true));

        return $this->paginated($request, $paginator);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate($this->rules());

        $organization = $this->access->resolveOrganization($request->user(), (int) $validated['organization_id']);
        $this->requireBuyer($request, $organization);

        $rfq = $this->rfqs->create($request->user(), $organization, $validated);
        $rfq->load(['buyerOrg.supplierProfile', 'buyer', 'items', 'categoryRef'])->loadCount(['quotes', 'invites']);

        return response()->json([
            'data' => (new TradeRfqResource($rfq))->resolve($request),
        ], 201);
    }

    public function show(Request $request, TradeRfq $rfq): JsonResponse
    {
        $this->access->assertCanViewRfq($request->user(), $rfq);

        $rfq->load([
            'buyerOrg.supplierProfile',
            'buyer',
            'items',
            'categoryRef',
            'awardedQuote.items',
            'awardedQuote.supplierOrg',
            'sourceListing',
        ])->loadCount(['quotes', 'invites']);

        $invited = $rfq->invites()->whereIn('supplier_org_id', $this->access->organizations($request->user())->pluck('id'))->exists();
        $rfq->setAttribute('viewer_invited', $invited);

        return response()->json([
            'data' => (new TradeRfqResource($rfq))->resolve($request),
        ]);
    }

    public function update(Request $request, TradeRfq $rfq): JsonResponse
    {
        $validated = $request->validate($this->rules(true));

        $rfq = $this->rfqs->update($request->user(), $rfq, $validated);
        $rfq->load(['buyerOrg.supplierProfile', 'buyer', 'items', 'categoryRef'])->loadCount(['quotes', 'invites']);

        return response()->json([
            'data' => (new TradeRfqResource($rfq))->resolve($request),
        ]);
    }

    public function publish(Request $request, TradeRfq $rfq): JsonResponse
    {
        $rfq = $this->rfqs->publish($request->user(), $rfq);
        $rfq->load(['buyerOrg.supplierProfile', 'buyer', 'items', 'categoryRef'])->loadCount(['quotes', 'invites']);

        return response()->json([
            'data' => (new TradeRfqResource($rfq))->resolve($request),
        ]);
    }

    public function invite(Request $request, TradeRfq $rfq): JsonResponse
    {
        $validated = $request->validate([
            'supplier_org_ids' => ['required', 'array', 'min:1', 'max:'.max(1, (int) config('atutu.trades.rfq.max_invites', 20))],
            'supplier_org_ids.*' => ['integer', 'min:1', 'exists:trade_organizations,id'],
        ]);

        $invites = $this->rfqs->invite($request->user(), $rfq, $validated['supplier_org_ids']);

        return response()->json([
            'data' => $invites->map(fn (TradeRfqInvite $invite) => [
                'id' => $invite->id,
                'supplier_org_id' => $invite->supplier_org_id,
                'status' => $invite->status,
            ])->values()->all(),
        ], 201);
    }

    public function declineInvite(Request $request, TradeRfq $rfq): JsonResponse
    {
        $validated = $request->validate([
            'organization_id' => ['required', 'integer', 'min:1', 'exists:trade_organizations,id'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $organization = $this->access->resolveOrganization($request->user(), (int) $validated['organization_id']);
        $invite = $this->rfqs->declineInvite($request->user(), $rfq, $organization, $validated['reason'] ?? null);

        return response()->json([
            'data' => [
                'id' => $invite->id,
                'status' => $invite->status,
            ],
        ]);
    }

    public function underReview(Request $request, TradeRfq $rfq): JsonResponse
    {
        $rfq = $this->rfqs->markUnderReview($request->user(), $rfq);

        return response()->json(['data' => (new TradeRfqResource($rfq))->resolve($request)]);
    }

    public function close(Request $request, TradeRfq $rfq): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $rfq = $this->rfqs->close($request->user(), $rfq, $validated['reason'] ?? null);

        return response()->json(['data' => (new TradeRfqResource($rfq))->resolve($request)]);
    }

    public function cancel(Request $request, TradeRfq $rfq): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $rfq = $this->rfqs->cancel($request->user(), $rfq, $validated['reason'] ?? null);

        return response()->json(['data' => (new TradeRfqResource($rfq))->resolve($request)]);
    }

    public function quotes(Request $request, TradeRfq $rfq): JsonResponse
    {
        $this->access->assertCanViewRfq($request->user(), $rfq);

        $organizationIds = $this->access->organizations($request->user())->pluck('id')->map(fn ($id) => (int) $id);
        $isBuyer = $rfq->buyer_user_id === $request->user()->id
            || ($rfq->buyer_org_id !== null && $organizationIds->contains((int) $rfq->buyer_org_id));

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(TradeQuote::STATUSES)],
            'limit' => ['nullable', 'integer', 'min:1', 'max:60'],
        ]);

        $query = $rfq->quotes()
            ->with(['items', 'supplierOrg.supplierProfile', 'rfq'])
            ->when(! $isBuyer, fn ($query) => $query->whereIn('supplier_org_id', $organizationIds->all()))
            ->when(isset($validated['status']), fn ($query) => $query->where('status', $validated['status']))
            ->latest('id');

        $paginator = $query->paginate((int) ($validated['limit'] ?? config('atutu.trades.list_limit', 30)));

        return response()->json([
            'data' => TradeQuoteResource::collection($paginator->items())->resolve($request),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    private function requireBuyer(Request $request, TradeOrganization $organization): void
    {
        $this->access->requireRole($request->user(), $organization, [
            TradeOrganizationMember::ROLE_OWNER,
            TradeOrganizationMember::ROLE_ADMIN,
            TradeOrganizationMember::ROLE_PROCUREMENT,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(bool $updating = false): array
    {
        $required = $updating ? 'sometimes' : 'required';
        $maxItems = max(1, (int) config('atutu.trades.rfq.max_items', 20));

        return [
            'organization_id' => [$updating ? 'sometimes' : 'required', 'integer', 'min:1', 'exists:trade_organizations,id'],
            'trade_category_id' => ['nullable', 'integer', 'exists:trade_categories,id'],
            'title' => [$required, 'string', 'max:180'],
            'description' => ['nullable', 'string', 'max:20000'],
            'category' => ['nullable', 'string', 'max:40'],
            'currency' => ['nullable', 'string', 'size:3'],
            'destination_country' => ['nullable', 'string', 'size:2'],
            'destination_city' => ['nullable', 'string', 'max:120'],
            'incoterm' => ['nullable', 'string', 'max:8'],
            'required_certifications' => ['nullable', 'array'],
            'required_certifications.*' => ['string', 'max:120'],
            'sample_required' => ['nullable', 'boolean'],
            'required_lead_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'visibility' => ['nullable', Rule::in(TradeRfq::VISIBILITIES)],
            'deadline_at' => ['nullable', 'date', 'after:now'],
            'items' => [$updating ? 'sometimes' : 'required', 'array', 'min:1', 'max:'.$maxItems],
            'items.*.name' => ['required', 'string', 'max:180'],
            'items.*.description' => ['nullable', 'string', 'max:5000'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.unit' => ['nullable', 'string', 'max:30'],
            'items.*.target_unit_price' => ['nullable', 'integer', 'min:1'],
            'items.*.specs' => ['nullable', 'array'],
        ];
    }

    private function paginated(Request $request, $paginator): JsonResponse
    {
        return response()->json([
            'data' => TradeRfqResource::collection($paginator->items())->resolve($request),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }
}
