<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Modules\Accounting\Models\PriceList;
use App\Modules\Accounting\Services\PriceListService;
use App\Modules\Accounting\Support\BooksPayload;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PriceListController extends AccountingController
{
    public function __construct(
        private readonly PriceListService $priceLists,
    ) {}

    public function index(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);
        $validated = $request->validate([
            'status' => ['nullable', 'string', 'in:active,archived,all'],
            'q' => ['nullable', 'string', 'max:80'],
        ]);

        $rows = PriceList::query()
            ->with(['party', 'items.item'])
            ->where('workspace_id', $workspace->id)
            ->when(($validated['status'] ?? 'active') !== 'all', fn ($query) => $query->where('status', $validated['status'] ?? PriceList::STATUS_ACTIVE))
            ->when($validated['q'] ?? null, function ($query) use ($validated): void {
                $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], (string) $validated['q']).'%';
                $query->where('name', 'like', $like);
            })
            ->orderBy('name')
            ->get();

        return response()->json([
            'data' => $rows->map(static fn (PriceList $row): array => BooksPayload::priceList($row))->all(),
            'meta' => ['total' => $rows->count()],
        ]);
    }

    public function options(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);
        $validated = $request->validate([
            'party_id' => ['nullable', 'integer'],
            'on' => ['nullable', 'date'],
        ]);

        return response()->json([
            'data' => $this->priceLists->options(
                $workspace,
                isset($validated['party_id']) ? (int) $validated['party_id'] : null,
                $validated['on'] ?? null,
            ),
        ]);
    }

    public function show(SuiteContext $context, int $priceList): JsonResponse
    {
        $this->authorize($context, SuiteAccess::ACTION_READ);
        $row = $this->find($context, PriceList::class, $priceList, 'No such price list in this workspace.');

        return response()->json(['price_list' => BooksPayload::priceList($row->load(['party', 'items.item']))]);
    }

    public function store(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context);
        $row = $this->priceLists->save($workspace, $request->validate($this->rules()));

        return response()->json(['price_list' => BooksPayload::priceList($row)], 201);
    }

    public function update(Request $request, SuiteContext $context, int $priceList): JsonResponse
    {
        $workspace = $this->authorize($context);
        $row = $this->find($context, PriceList::class, $priceList, 'No such price list in this workspace.');
        $saved = $this->priceLists->save($workspace, $request->validate($this->rules(false)), $row);

        return response()->json(['price_list' => BooksPayload::priceList($saved)]);
    }

    public function archive(SuiteContext $context, int $priceList): JsonResponse
    {
        $this->authorize($context);
        $row = $this->find($context, PriceList::class, $priceList, 'No such price list in this workspace.');

        return response()->json(['price_list' => BooksPayload::priceList($this->priceLists->archive($row))]);
    }

    private function rules(bool $create = true): array
    {
        return [
            'name' => [$create ? 'required' : 'sometimes', 'string', 'min:2', 'max:120'],
            'party_id' => ['nullable', 'integer'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date'],
            'status' => ['sometimes', 'string', 'in:active,archived'],
            'items' => [$create ? 'required' : 'sometimes', 'array'],
            'items.*.item_id' => ['required', 'integer'],
            'items.*.unit_amount' => ['required', 'integer', 'min:0'],
            'items.*.min_quantity' => ['sometimes', 'integer', 'min:1'],
        ];
    }
}
