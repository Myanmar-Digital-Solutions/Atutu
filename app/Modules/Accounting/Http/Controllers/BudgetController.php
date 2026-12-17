<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Modules\Accounting\Models\Budget;
use App\Modules\Accounting\Models\BudgetLine;
use App\Modules\Accounting\Services\BudgetService;
use App\Modules\Accounting\Support\BooksPayload;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What the workspace meant to happen.
 *
 * These routes only ever write the plan. Whether the plan held is a question for
 * the ledger, and the desk that shows both reads the variance report rather than
 * asking here — a budget that could report its own progress would be one number
 * short of the truth.
 */
class BudgetController extends AccountingController
{
    public function index(Request $request, SuiteContext $context, BudgetService $budgets): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);
        [$from, $to] = $this->period($request);

        $rows = $budgets->listFor($workspace, $from, $to);

        return response()->json([
            'data' => $rows->map(static fn (Budget $budget): array => BooksPayload::budget($budget))->values()->all(),
            'meta' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'count' => $rows->count(),
            ],
        ]);
    }

    public function show(SuiteContext $context, int $budget): JsonResponse
    {
        $this->authorize($context, SuiteAccess::ACTION_READ);
        $row = $this->find($context, Budget::class, $budget, 'No such budget in this workspace.');

        return response()->json(['budget' => BooksPayload::budget($row->load('lines'))]);
    }

    public function store(Request $request, SuiteContext $context, BudgetService $budgets): JsonResponse
    {
        $workspace = $this->authorize($context);

        $budget = $budgets->save($workspace, $this->attributes($request, $context));

        return response()->json(['budget' => BooksPayload::budget($budget)], 201);
    }

    public function update(Request $request, SuiteContext $context, BudgetService $budgets, int $budget): JsonResponse
    {
        $workspace = $this->authorize($context);
        $row = $this->find($context, Budget::class, $budget, 'No such budget in this workspace.');

        // A patch that leaves something out means the same plan, not a plan
        // quietly reset: a budget written as 120,000 a year should not become
        // zero because someone only came back to change the note.
        $attributes = $this->attributes($request, $context) + [
            'account_id' => (int) $row->account_id,
            'period_start' => $row->period_start?->toDateString(),
            'period_end' => $row->period_end?->toDateString(),
            'amount' => (int) $row->amount,
            'notes' => $row->notes,
            'lines' => $row->lines->map(static fn (BudgetLine $line): array => [
                'month' => $line->month?->toDateString(),
                'amount' => (int) $line->amount,
            ])->values()->all(),
        ];

        return response()->json(['budget' => BooksPayload::budget($budgets->save($workspace, $attributes, $row))]);
    }

    public function destroy(SuiteContext $context, BudgetService $budgets, int $budget): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_MANAGE);
        $row = $this->find($context, Budget::class, $budget, 'No such budget in this workspace.');
        $budgets->remove($workspace, $row);

        return response()->json(['message' => 'The plan is gone. Nothing booked changed.']);
    }

    /**
     * @return array<string, mixed>
     */
    private function attributes(Request $request, SuiteContext $context): array
    {
        $validated = $request->validate([
            'account_id' => ['sometimes', 'required', 'integer'],
            // A year or a month, not necessarily a day: 2026 and 2026-04 both mean
            // a stretch of whole months, and the service works out which.
            'period_start' => ['sometimes', 'required', 'string', 'max:10'],
            'period_end' => ['nullable', 'string', 'max:10'],
            'amount' => ['nullable', 'integer', 'min:0', 'max:1000000000000'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'lines' => ['nullable', 'array', 'max:120'],
            'lines.*.month' => ['required', 'string', 'max:10'],
            'lines.*.amount' => ['required', 'integer', 'min:0', 'max:1000000000000'],
        ]);

        $validated['created_by'] = $context->member()?->user_id;

        return $validated;
    }
}
