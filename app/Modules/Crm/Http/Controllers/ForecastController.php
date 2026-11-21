<?php

namespace App\Modules\Crm\Http\Controllers;

use App\Modules\Crm\Models\ForecastTarget;
use App\Modules\Crm\Models\Pipeline;
use App\Modules\Crm\Services\ForecastService;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteContext;
use App\Modules\Wallet\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * The month the sales team expects, beside the month the business planned.
 *
 * A forecast is only useful next to a number somebody committed to, so both come
 * back from one call: the buckets the open deals fall into, and the target the
 * shop set for the same period. Reading them separately is how a month ends up
 * "looking good" while it is a third short.
 *
 * The window is a month because that is how a target is written. Pass `period` as
 * any day in it and the whole month is read.
 */
class ForecastController extends CrmController
{
    public function __construct(private readonly ForecastService $forecast) {}

    public function show(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);
        $validated = $request->validate([
            'period' => ['nullable', 'date'],
            'pipeline_id' => ['nullable', 'integer'],
            'owners' => ['nullable', 'boolean'],
        ]);

        $period = isset($validated['period']) ? Carbon::parse((string) $validated['period']) : null;
        $pipeline = $this->pipeline($context, $validated['pipeline_id'] ?? null);

        return response()->json(
            $this->forecast->forecast($workspace, $period, $pipeline, filter_var($validated['owners'] ?? false, FILTER_VALIDATE_BOOLEAN))
            + [
                'committed_at' => ForecastService::COMMITTED_AT,
                'best_case_at' => ForecastService::BEST_CASE_AT,
                'currency_label' => Money::label($workspace->currencyCode()),
                'targets' => $this->targets($workspace, $period ?? Carbon::today()),
                'pipelines' => Pipeline::query()
                    ->where('workspace_id', $workspace->id)
                    ->orderBy('is_default', 'desc')
                    ->orderBy('id')
                    ->get(['id', 'name', 'is_default'])
                    ->map(static fn (Pipeline $row): array => [
                        'id' => (int) $row->id,
                        'name' => $row->name,
                        'is_default' => (bool) $row->is_default,
                    ])
                    ->values()
                    ->all(),
            ],
        );
    }

    public function storeTarget(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->allow($context, 'deals.forecast', SuiteAccess::ACTION_MANAGE);

        $validated = $request->validate([
            'period' => ['required', 'date'],
            'member_id' => ['nullable', 'integer'],
            'amount' => ['required', 'integer', 'between:0,1000000000000'],
            'note' => ['nullable', 'string', 'max:300'],
        ]);

        $target = $this->forecast->saveTarget($workspace, $validated);

        // A month already on the board is amended, not added to, so the second
        // write of the same month answers 200 rather than claiming a new row.
        return response()->json(
            ['target' => $this->present($target)],
            $target->wasRecentlyCreated ? 201 : 200,
        );
    }

    public function destroyTarget(SuiteContext $context, int $target): JsonResponse
    {
        $this->allow($context, 'deals.forecast', SuiteAccess::ACTION_MANAGE);
        $row = $this->find($context, ForecastTarget::class, $target, 'No such target in this workspace.');
        $this->forecast->removeTarget($row);

        return response()->json(['removed' => $target]);
    }

    /**
     * Every target this workspace has written, most recent month first: the
     * screen shows the shape of the year rather than one month at a time.
     *
     * @return list<array<string, mixed>>
     */
    private function targets(SuiteWorkspace $workspace, Carbon $period): array
    {
        return $this->forecast->targets($workspace, $period)
            ->map(static fn (ForecastTarget $target): array => self::present($target))
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private static function present(ForecastTarget $target): array
    {
        return [
            'id' => (int) $target->id,
            'member_id' => $target->member_id === null ? null : (int) $target->member_id,
            'member' => $target->member?->user?->name,
            'for_everyone' => $target->isForEveryone(),
            'period' => $target->period?->toDateString(),
            'amount' => (int) $target->amount,
            'currency' => $target->currency,
            'note' => $target->note,
        ];
    }

    private function pipeline(SuiteContext $context, mixed $id): ?Pipeline
    {
        if ($id === null || $id === '' || (int) $id === 0) {
            return null;
        }

        return $this->find($context, Pipeline::class, (int) $id, 'No such pipeline in this workspace.');
    }
}
