<?php

namespace App\Modules\GoldPos\Http\Controllers;

use App\Modules\GoldPos\Models\Branch;
use App\Modules\GoldPos\Services\BranchService;
use App\Modules\GoldPos\Services\StockService;
use App\Modules\GoldPos\Support\GoldPayload;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The counters a shop trades from.
 *
 * Branches are free to open — the product sells unlimited counters — but a
 * counter only closes once it holds neither gold nor somebody's loan, because a
 * drawer that has been orphaned is a drawer nobody can explain later.
 */
class GoldBranchController extends GoldPosController
{
    public function __construct(
        private readonly BranchService $branches,
        private readonly StockService $stock,
    ) {}

    public function index(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context);
        $units = $this->units($context);
        $unit = $this->unit($request, $context);
        $holdings = collect($this->stock->byBranch($workspace))
            ->keyBy(static fn (array $row): int => (int) $row['branch']['id']);

        return response()->json([
            'data' => $this->branches->list($workspace)
                ->map(function (Branch $branch) use ($units, $unit, $holdings): array {
                    $hand = $holdings->get((int) $branch->id);

                    return GoldPayload::branch($branch) + [
                        'lots' => (int) ($hand['lots'] ?? 0),
                        'custody_lots' => (int) ($hand['pawned_lots'] ?? 0),
                        'lent_out' => (int) ($hand['lent_out'] ?? 0),
                    ] + GoldPayload::weight($units, $unit, (int) ($hand['weight_ug'] ?? 0));
                })
                ->values()
                ->all(),
            'meta' => [
                'total' => $this->branches->count($workspace),
                'ceiling' => config('atutu.suite.gold.branches_max'),
            ],
        ]);
    }

    public function store(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_MANAGE);

        return response()->json(
            ['branch' => GoldPayload::branch($this->branches->save($workspace, $this->fields($request, true)))],
            201,
        );
    }

    public function update(Request $request, SuiteContext $context, int $branch): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_MANAGE);
        $row = $this->find($context, Branch::class, $branch, 'No such counter in this workspace.');

        return response()->json([
            'branch' => GoldPayload::branch($this->branches->save($workspace, $this->fields($request, false), $row)),
        ]);
    }

    public function destroy(SuiteContext $context, int $branch): JsonResponse
    {
        $this->authorize($context, SuiteAccess::ACTION_MANAGE);
        $row = $this->find($context, Branch::class, $branch, 'No such counter in this workspace.');

        return response()->json(['branch' => GoldPayload::branch($this->branches->deactivate($row))]);
    }

    /**
     * @return array<string, mixed>
     */
    private function fields(Request $request, bool $creating): array
    {
        return $request->validate([
            'name' => [$creating ? 'required' : 'nullable', 'string', 'min:2', 'max:120'],
            'code' => [$creating ? 'required' : 'nullable', 'string', 'max:20'],
            'address' => ['nullable', 'string', 'max:200'],
            'phone' => ['nullable', 'string', 'max:30'],
            'is_head_office' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
        ]);
    }
}
