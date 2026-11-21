<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Modules\Accounting\Models\TaxRate;
use App\Modules\Accounting\Services\TaxRateService;
use App\Modules\Accounting\Support\BooksPayload;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The taxes a workspace charges and pays.
 */
class TaxRateController extends AccountingController
{
    public function index(SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);

        $rates = TaxRate::query()
            ->where('workspace_id', $workspace->id)
            ->orderByDesc('is_default')
            ->orderBy('rate_percent')
            ->get();

        return response()->json([
            'data' => $rates->map(static fn (TaxRate $rate): array => BooksPayload::taxRate($rate))->values()->all(),
            'meta' => ['applies_to' => TaxRate::APPLIES],
        ]);
    }

    public function store(Request $request, SuiteContext $context, TaxRateService $rates): JsonResponse
    {
        $workspace = $this->authorize($context);

        return response()->json(
            ['tax_rate' => BooksPayload::taxRate($rates->save($workspace, $this->rules($request)))],
            201,
        );
    }

    public function update(Request $request, SuiteContext $context, TaxRateService $rates, int $taxRate): JsonResponse
    {
        $workspace = $this->authorize($context);
        $row = $this->find($context, TaxRate::class, $taxRate, 'No such tax rate in this workspace.');

        return response()->json([
            'tax_rate' => BooksPayload::taxRate($rates->save($workspace, $this->rules($request, false), $row)),
        ]);
    }

    public function destroy(SuiteContext $context, TaxRateService $rates, int $taxRate): JsonResponse
    {
        $this->authorize($context, SuiteAccess::ACTION_MANAGE);
        $row = $this->find($context, TaxRate::class, $taxRate, 'No such tax rate in this workspace.');
        $rates->remove($row);

        return response()->json(['message' => $row->name.' removed.']);
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(Request $request, bool $create = true): array
    {
        $presence = $create ? 'required' : 'sometimes';

        return $request->validate([
            'name' => [$presence, 'string', 'min:2', 'max:80'],
            'rate_percent' => [$presence, 'numeric', 'between:0,100'],
            'applies_to' => ['nullable', 'string', 'in:'.implode(',', TaxRate::APPLIES)],
            'account_id' => ['nullable', 'integer'],
            'is_default' => ['sometimes', 'boolean'],
        ]);
    }
}
