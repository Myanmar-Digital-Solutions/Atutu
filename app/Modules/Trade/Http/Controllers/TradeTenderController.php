<?php

namespace App\Modules\Trade\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Trade\Http\Resources\TradeTenderBidResource;
use App\Modules\Trade\Http\Resources\TradeTenderLotResource;
use App\Modules\Trade\Http\Resources\TradeTenderResource;
use App\Modules\Trade\Models\TradeTender;
use App\Modules\Trade\Models\TradeTenderBid;
use App\Modules\Trade\Models\TradeTenderClarification;
use App\Modules\Trade\Models\TradeTenderLot;
use App\Modules\Trade\Services\TenderService;
use App\Modules\Trade\Services\TradeAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TradeTenderController extends Controller
{
    public function __construct(
        private readonly TradeAccessService $access,
        private readonly TenderService $tenders,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', 'string', 'max:40'],
            'method' => ['nullable', Rule::in(TradeTender::METHODS)],
            'status' => ['nullable', Rule::in([
                TradeTender::STATUS_PUBLISHED,
                TradeTender::STATUS_CLOSED,
                TradeTender::STATUS_EVALUATING,
                TradeTender::STATUS_AWARDED,
                TradeTender::STATUS_FAILED,
            ])],
            'sort' => ['nullable', Rule::in(['newest', 'deadline', 'budget'])],
            'limit' => ['nullable', 'integer', 'min:1', 'max:60'],
        ]);

        $query = TradeTender::query()
            ->whereIn('status', $validated['status'] !== null ? [$validated['status']] : [
                TradeTender::STATUS_PUBLISHED,
                TradeTender::STATUS_CLOSED,
                TradeTender::STATUS_EVALUATING,
                TradeTender::STATUS_AWARDED,
                TradeTender::STATUS_FAILED,
            ])
            ->with(['agency', 'lots'])
            ->withCount(['bids', 'orders'])
            ->when(! empty($validated['q']), function ($query) use ($validated): void {
                $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], trim((string) $validated['q'])).'%';
                $query->where(fn ($inner) => $inner
                    ->where('title', 'like', $term)
                    ->orWhere('description', 'like', $term));
            })
            ->when(! empty($validated['category']), fn ($query) => $query->where('category', $validated['category']))
            ->when(! empty($validated['method']), fn ($query) => $query->where('method', $validated['method']));

        if (($validated['sort'] ?? 'newest') === 'deadline') {
            $query->orderBy('submission_deadline_at');
        } elseif (($validated['sort'] ?? 'newest') === 'budget') {
            $query->orderByDesc('budget');
        } else {
            $query->latest('id');
        }

        return $this->paginated($request, $query->paginate((int) ($validated['limit'] ?? config('atutu.trades.list_limit', 30))));
    }

    public function show(Request $request, TradeTender $tender): JsonResponse
    {
        $this->access->assertCanViewTender($request->user(), $tender);

        $tender->load(['agency', 'lots', 'awardedBid', 'clarifications' => function ($query) use ($request, $tender): void {
            if (! $this->access->canViewTenderBids($request->user(), $tender)) {
                $query->where('is_public', true);
            }

            $query->latest('id');
        }]);

        $tender->bids_visible = $tender->isOpened();

        return response()->json([
            'data' => (new TradeTenderResource($tender))->resolve($request),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $this->validateTender($request);

        $organization = $this->access->resolveOrganization($request->user(), (int) $validated['organization_id']);
        $tender = $this->tenders->create($request->user(), $organization, $validated);

        return response()->json([
            'data' => (new TradeTenderResource($tender))->resolve($request),
        ], 201);
    }

    public function update(Request $request, TradeTender $tender): JsonResponse
    {
        $validated = $this->validateTender($request, true);

        if (isset($validated['organization_id'])) {
            $this->access->resolveOrganization($request->user(), (int) $validated['organization_id']);
        }

        $tender = $this->tenders->update($request->user(), $tender, $validated);

        return response()->json([
            'data' => (new TradeTenderResource($tender))->resolve($request),
        ]);
    }

    public function storeLot(Request $request, TradeTender $tender): JsonResponse
    {
        $validated = $request->validate([
            'lot_no' => ['nullable', 'integer', 'min:1'],
            'title' => ['required', 'string', 'max:180'],
            'description' => ['nullable', 'string'],
            'quantity' => ['required', 'integer', 'min:1'],
            'unit' => ['nullable', 'string', 'max:30'],
            'budget' => ['nullable', 'integer', 'min:0'],
            'specs' => ['nullable', 'array'],
            'delivery_at' => ['nullable', 'date'],
        ]);

        $lot = $this->tenders->addLot($request->user(), $tender, $validated);

        return response()->json([
            'data' => (new TradeTenderLotResource($lot))->resolve($request),
        ], 201);
    }

    public function updateLot(Request $request, TradeTender $tender, TradeTenderLot $lot): JsonResponse
    {
        $validated = $request->validate([
            'title' => ['sometimes', 'string', 'max:180'],
            'description' => ['sometimes', 'nullable', 'string'],
            'quantity' => ['sometimes', 'integer', 'min:1'],
            'unit' => ['sometimes', 'nullable', 'string', 'max:30'],
            'budget' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'specs' => ['sometimes', 'nullable', 'array'],
            'delivery_at' => ['sometimes', 'nullable', 'date'],
        ]);

        $lot = $this->tenders->updateLot($request->user(), $tender, $lot, $validated);

        return response()->json([
            'data' => (new TradeTenderLotResource($lot))->resolve($request),
        ]);
    }

    public function publish(Request $request, TradeTender $tender): JsonResponse
    {
        $tender = $this->tenders->publish($request->user(), $tender);

        return $this->respond($request, $tender);
    }

    public function close(Request $request, TradeTender $tender): JsonResponse
    {
        $tender = $this->tenders->close($request->user(), $tender);

        return $this->respond($request, $tender);
    }

    public function open(Request $request, TradeTender $tender): JsonResponse
    {
        $tender = $this->tenders->open($request->user(), $tender);

        return $this->respond($request, $tender);
    }

    public function cancel(Request $request, TradeTender $tender): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $tender = $this->tenders->cancel($request->user(), $tender, $validated['reason']);

        return $this->respond($request, $tender);
    }

    public function clarifications(Request $request, TradeTender $tender): JsonResponse
    {
        $this->access->assertCanViewTender($request->user(), $tender);

        $query = $tender->clarifications()->latest('id');

        if (! $this->access->canViewTenderBids($request->user(), $tender)) {
            $query->where('is_public', true);
        }

        return response()->json([
            'data' => $query->get()->map(fn (TradeTenderClarification $clarification) => [
                'id' => $clarification->id,
                'question' => $clarification->question,
                'answer' => $clarification->answer,
                'asked_by_org_id' => $clarification->asked_by_org_id,
                'answered_at' => optional($clarification->answered_at)->toIso8601String(),
                'is_public' => (bool) $clarification->is_public,
                'created_at' => optional($clarification->created_at)->toIso8601String(),
            ])->values()->all(),
        ]);
    }

    public function storeClarification(Request $request, TradeTender $tender): JsonResponse
    {
        $validated = $request->validate([
            'question' => ['required', 'string', 'max:4000'],
            'organization_id' => ['nullable', 'integer', 'min:1', 'exists:trade_organizations,id'],
        ]);

        $supplier = isset($validated['organization_id'])
            ? $this->access->resolveOrganization($request->user(), (int) $validated['organization_id'])
            : null;

        $clarification = $this->tenders->askClarification($request->user(), $tender, $validated['question'], $supplier);

        return response()->json([
            'data' => [
                'id' => $clarification->id,
                'question' => $clarification->question,
                'answer' => null,
                'is_public' => (bool) $clarification->is_public,
                'created_at' => optional($clarification->created_at)->toIso8601String(),
            ],
        ], 201);
    }

    public function answerClarification(Request $request, TradeTender $tender, TradeTenderClarification $clarification): JsonResponse
    {
        $validated = $request->validate([
            'answer' => ['required', 'string', 'max:8000'],
        ]);

        $clarification = $this->tenders->answerClarification($request->user(), $tender, $clarification, $validated['answer']);

        return response()->json([
            'data' => [
                'id' => $clarification->id,
                'question' => $clarification->question,
                'answer' => $clarification->answer,
                'answered_at' => optional($clarification->answered_at)->toIso8601String(),
                'is_public' => (bool) $clarification->is_public,
            ],
        ]);
    }

    public function bids(Request $request, TradeTender $tender): JsonResponse
    {
        abort_if(! $this->access->canViewTenderBids($request->user(), $tender), 403, 'Only the agency committee can view tender bids.');

        if (! $tender->isOpened()) {
            abort(403, 'Bid details are sealed until the tender is opened.');
        }

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(TradeTenderBid::STATUSES)],
        ]);

        $bids = $tender->bids()
            ->with(['items.lot', 'supplierOrg', 'evaluations'])
            ->when(isset($validated['status']), fn ($query) => $query->where('status', $validated['status']))
            ->orderBy('total_amount')
            ->get();

        return response()->json([
            'data' => TradeTenderBidResource::collection($bids)->resolve($request),
        ]);
    }

    public function report(Request $request, TradeTender $tender): JsonResponse
    {
        abort_if(! $this->access->canViewTenderBids($request->user(), $tender), 403, 'Only the agency committee can view the award report.');

        $bids = $tender->bids()->with(['supplierOrg', 'evaluations'])->get();

        $ranked = $bids
            ->filter(fn (TradeTenderBid $bid) => $bid->total_score !== null)
            ->sortByDesc(fn (TradeTenderBid $bid) => (float) $bid->total_score)
            ->values();

        return response()->json([
            'data' => [
                'tender' => [
                    'id' => $tender->id,
                    'number' => $tender->number,
                    'title' => $tender->title,
                    'status' => $tender->status,
                    'evaluation_method' => $tender->evaluation_method,
                    'awarded_bid_id' => $tender->awarded_bid_id,
                ],
                'totals' => [
                    'bids' => $bids->count(),
                    'submitted' => $bids->where('status', TradeTenderBid::STATUS_SUBMITTED)->count(),
                    'shortlisted' => $bids->where('status', TradeTenderBid::STATUS_SHORTLISTED)->count(),
                    'disqualified' => $bids->where('status', TradeTenderBid::STATUS_DISQUALIFIED)->count(),
                    'evaluations' => $tender->evaluations()->whereNotNull('submitted_at')->count(),
                ],
                'ranking' => $ranked->map(fn (TradeTenderBid $bid, int $index) => [
                    'rank' => $index + 1,
                    'bid_id' => $bid->id,
                    'supplier_org_id' => $bid->supplier_org_id,
                    'supplier_name' => $bid->supplierOrg?->name,
                    'total_amount' => (int) $bid->total_amount,
                    'technical_score' => $bid->technical_score === null ? null : (float) $bid->technical_score,
                    'financial_score' => $bid->financial_score === null ? null : (float) $bid->financial_score,
                    'total_score' => $bid->total_score === null ? null : (float) $bid->total_score,
                    'status' => $bid->status,
                ])->values()->all(),
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateTender(Request $request, bool $updating = false): array
    {
        return $request->validate([
            'organization_id' => [$updating ? 'sometimes' : 'required', 'integer', 'min:1', 'exists:trade_organizations,id'],
            'title' => [$updating ? 'sometimes' : 'required', 'string', 'max:200'],
            'description' => ['nullable', 'string'],
            'method' => ['sometimes', Rule::in(TradeTender::METHODS)],
            'category' => ['nullable', 'string', 'max:40'],
            'budget' => ['nullable', 'integer', 'min:0'],
            'currency' => ['nullable', 'string', 'size:3'],
            'submission_deadline_at' => [$updating ? 'sometimes' : 'required', 'date'],
            'opening_at' => [$updating ? 'sometimes' : 'required', 'date'],
            'evaluation_deadline_at' => ['nullable', 'date'],
            'evaluation_method' => ['sometimes', Rule::in(TradeTender::EVALUATION_METHODS)],
            'evaluation_criteria' => ['nullable', 'array'],
            'evaluation_criteria.technical' => ['nullable', 'integer', 'min:0', 'max:100'],
            'evaluation_criteria.price' => ['nullable', 'integer', 'min:0', 'max:100'],
            'eligibility' => ['nullable', 'array'],
            'requires_bid_bond' => ['sometimes', 'boolean'],
            'bid_bond_amount' => ['nullable', 'integer', 'min:1'],
            'lots' => [$updating ? 'sometimes' : 'required', 'array', 'min:1'],
            'lots.*.lot_no' => ['nullable', 'integer', 'min:1'],
            'lots.*.title' => ['required', 'string', 'max:180'],
            'lots.*.description' => ['nullable', 'string'],
            'lots.*.quantity' => ['required', 'integer', 'min:1'],
            'lots.*.unit' => ['nullable', 'string', 'max:30'],
            'lots.*.budget' => ['nullable', 'integer', 'min:0'],
            'lots.*.specs' => ['nullable', 'array'],
            'lots.*.delivery_at' => ['nullable', 'date'],
        ]);
    }

    private function respond(Request $request, TradeTender $tender): JsonResponse
    {
        $tender->load(['agency', 'lots']);
        $tender->bids_visible = $tender->isOpened();

        return response()->json([
            'data' => (new TradeTenderResource($tender))->resolve($request),
        ]);
    }

    private function paginated(Request $request, $paginator): JsonResponse
    {
        return response()->json([
            'data' => TradeTenderResource::collection($paginator->items())->resolve($request),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }
}
