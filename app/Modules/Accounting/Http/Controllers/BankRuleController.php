<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Modules\Accounting\Models\BankAccount;
use App\Modules\Accounting\Models\BankRule;
use App\Modules\Accounting\Models\BankTransaction;
use App\Modules\Accounting\Services\BankRuleService;
use App\Modules\Accounting\Support\BooksPayload;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Banking rules: what the machine is allowed to decide about a statement row.
 *
 * Every route here reads or writes rules and their effect on the merchant's own
 * feed. Nothing takes a shortcut around the ledger — a rule that matches is a
 * rule that ends inside the same matching service a person uses.
 */
class BankRuleController extends AccountingController
{
    public function index(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);
        $validated = $request->validate([
            'bank_account_id' => ['nullable', 'integer'],
            'active' => ['nullable', 'boolean'],
        ]);

        $rules = BankRule::query()
            ->with(['bankAccount', 'account', 'party'])
            ->where('workspace_id', $workspace->id)
            ->when($validated['bank_account_id'] ?? null, fn ($q, $id) => $q->where('bank_account_id', (int) $id))
            ->when($request->has('active'), fn ($q) => $q->where('is_active', $request->boolean('active')))
            ->orderBy('priority')
            ->orderBy('id')
            ->get();

        return response()->json([
            'data' => $rules->map(static fn (BankRule $rule): array => BooksPayload::bankRule($rule))->all(),
            'meta' => [
                'total' => $rules->count(),
                'applied' => (int) $rules->sum('applied_count'),
                'actions' => BankRule::ACTIONS,
                'fields' => BankRule::FIELDS,
                'operators' => BankRule::OPERATORS,
            ],
        ]);
    }

    public function store(Request $request, SuiteContext $context, BankRuleService $rules): JsonResponse
    {
        $workspace = $this->authorize($context);
        $validated = $request->validate($this->rules());

        $rule = $rules->save($workspace, $context->member(), $validated);

        return response()->json(['rule' => BooksPayload::bankRule($rule)], 201);
    }

    public function update(
        Request $request,
        SuiteContext $context,
        BankRuleService $rules,
        int $rule,
    ): JsonResponse {
        $workspace = $this->authorize($context);
        $row = $this->find($context, BankRule::class, $rule, 'No such rule in this workspace.');
        $validated = $request->validate($this->rules(false));

        return response()->json([
            'rule' => BooksPayload::bankRule($rules->save($workspace, $context->member(), $validated, $row)),
        ]);
    }

    public function destroy(SuiteContext $context, BankRuleService $rules, int $rule): JsonResponse
    {
        $this->authorize($context);
        $row = $this->find($context, BankRule::class, $rule, 'No such rule in this workspace.');
        $rules->destroy($row);

        return response()->json(['deleted' => true]);
    }

    /**
     * Ask which rule would take this row, without letting it take anything.
     */
    public function preview(SuiteContext $context, BankRuleService $rules, int $transaction): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);
        $row = $this->find($context, BankTransaction::class, $transaction, 'No such feed row in this workspace.');

        return response()->json($rules->preview($workspace, $row));
    }

    /**
     * Run the rules over the uncleared feed. Dry-run first is the honest order:
     * a merchant sees the plan, then lets it write.
     */
    public function sweep(Request $request, SuiteContext $context, BankRuleService $rules): JsonResponse
    {
        $workspace = $this->authorize($context);
        $validated = $request->validate([
            'bank_account_id' => ['nullable', 'integer'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:2000'],
            'dry_run' => ['nullable', 'boolean'],
        ]);

        $account = null;

        if (! empty($validated['bank_account_id'])) {
            $account = $this->find($context, BankAccount::class, (int) $validated['bank_account_id'], 'No such bank account in this workspace.');
        }

        $result = $rules->sweep(
            $workspace,
            $context->member(),
            $account,
            (int) ($validated['limit'] ?? 500),
            (bool) ($validated['dry_run'] ?? false),
        );

        return response()->json($result);
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(bool $create = true): array
    {
        $presence = $create ? 'required' : 'sometimes';

        return [
            'name' => [$presence, 'string', 'min:2', 'max:120'],
            'bank_account_id' => ['nullable', 'integer'],
            'match_all' => ['nullable', 'boolean'],
            'conditions' => [$presence, 'array', 'min:1', 'max:8'],
            'conditions.*.field' => ['required', 'string', 'in:'.implode(',', BankRule::FIELDS)],
            'conditions.*.operator' => ['required', 'string', 'in:'.implode(',', BankRule::OPERATORS)],
            'conditions.*.value' => ['required'],
            'conditions.*.value2' => ['nullable'],
            'action' => [$presence, 'string', 'in:'.implode(',', BankRule::ACTIONS)],
            'account_id' => ['nullable', 'integer'],
            'party_id' => ['nullable', 'integer'],
            'priority' => ['nullable', 'integer', 'min:1', 'max:999'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }
}
