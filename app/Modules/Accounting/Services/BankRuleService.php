<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\BankAccount;
use App\Modules\Accounting\Models\BankRule;
use App\Modules\Accounting\Models\BankTransaction;
use App\Modules\Accounting\Models\Document;
use App\Modules\Accounting\Models\Party;
use App\Modules\Accounting\Models\Payment;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Validation\ValidationException;

/**
 * The banking rule engine: read a statement row, decide what it is, act on it.
 *
 * A rule never invents its own money movement. `ignore`, `party` and `document`
 * all end inside BankService::match(), and `expense`/`income` first raise the
 * document and then match through the same door — so a row the machine handled
 * is book-for-book a row a person handled, and the audit trail does not have two
 * classes of truth in it.
 */
class BankRuleService
{
    private const MAX_CONDITIONS = 8;

    public function __construct(
        private readonly BankService $bank,
        private readonly DocumentService $documents,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function save(
        SuiteWorkspace $workspace,
        ?SuiteMember $actor,
        array $attributes,
        ?BankRule $rule = null,
    ): BankRule {
        $name = trim((string) ($attributes['name'] ?? $rule?->name ?? ''));
        $action = (string) ($attributes['action'] ?? $rule?->action ?? BankRule::ACTION_IGNORE);

        // A patch that says nothing about the conditions keeps the ones on file;
        // one that mentions them replaces the whole set, because a half-edited
        // rule is the kind that matches the wrong week.
        $conditions = array_key_exists('conditions', $attributes)
            ? $this->cleanConditions($attributes['conditions'])
            : (array) ($rule?->conditions ?? []);

        if ($name === '' || mb_strlen($name) > 120) {
            throw ValidationException::withMessages(['name' => ['Give the rule a name up to 120 characters.']]);
        }

        if (! in_array($action, BankRule::ACTIONS, true)) {
            throw ValidationException::withMessages(['action' => ['Choose ignore, contact, document, expense or income.']]);
        }

        if ($conditions === []) {
            throw ValidationException::withMessages(['conditions' => ['A rule needs at least one condition to read.']]);
        }

        $clash = BankRule::query()
            ->where('workspace_id', $workspace->id)
            ->where('name', $name)
            ->when($rule !== null, fn ($query) => $query->whereKeyNot($rule->id))
            ->exists();

        if ($clash) {
            throw ValidationException::withMessages(['name' => ['A rule with that name already exists.']]);
        }

        $accountId = $this->accountFor(
            $workspace,
            $action,
            $attributes['account_id'] ?? $rule?->account_id,
        );
        $partyId = $this->partyFor(
            $workspace,
            $action,
            $attributes['party_id'] ?? $rule?->party_id,
        );

        return BusinessSchema::transaction(function () use ($workspace, $actor, $attributes, $rule, $name, $action, $conditions, $accountId, $partyId): BankRule {
            $row = $rule ?? new BankRule(['workspace_id' => $workspace->id]);

            $row->fill([
                'workspace_id' => $workspace->id,
                'name' => $name,
                'bank_account_id' => $this->bankAccountFor($workspace, $attributes['bank_account_id'] ?? $rule?->bank_account_id),
                'match_all' => (bool) ($attributes['match_all'] ?? true),
                'conditions' => $conditions,
                'action' => $action,
                'account_id' => $accountId,
                'party_id' => $partyId,
                'priority' => max(1, min(999, (int) ($attributes['priority'] ?? $row->priority ?? 100))),
                'is_active' => (bool) ($attributes['is_active'] ?? $row->is_active ?? true),
            ]);

            if ($row->created_by === null) {
                $row->created_by = $actor?->user_id;
            }

            $row->save();

            return $row->fresh()->load('bankAccount', 'account', 'party');
        });
    }

    public function destroy(BankRule $rule): void
    {
        // Rows the rule already matched keep their own history; only the link back
        // to a deleted rule goes away.
        BankTransaction::query()->where('rule_id', $rule->id)->update(['rule_id' => null]);

        $rule->delete();
    }

    /**
     * Which rule would take this row, without touching anything.
     *
     * @return array{rule: array<string, mixed>|null, reason: string|null}
     */
    public function preview(SuiteWorkspace $workspace, BankTransaction $row): array
    {
        $rule = $this->findRule($workspace, $row);

        return [
            'rule' => $rule === null ? null : $this->describe($rule),
            'reason' => $rule === null ? 'No active rule reads this row.' : null,
        ];
    }

    /**
     * Run the first matching rule over one row.
     *
     * @return array{row: BankTransaction, rule: BankRule|null, action: string|null, document: Document|null, payment: Payment|null, reason: string|null}
     */
    public function apply(SuiteWorkspace $workspace, ?SuiteMember $actor, BankTransaction $row, bool $dryRun = false): array
    {
        $rule = $this->findRule($workspace, $row);
        $out = [
            'row' => $row,
            'rule' => $rule,
            'action' => $rule?->action,
            'document' => null,
            'payment' => null,
            'reason' => null,
        ];

        if ($rule === null) {
            $out['reason'] = 'No active rule reads this row.';

            return $out;
        }

        if ($row->status !== BankTransaction::STATUS_UNCLEARED) {
            $out['reason'] = 'That row is already '.$row->status.'.';

            return $out;
        }

        $actor = $actor ?? $this->ownerMember($workspace);

        if ($actor === null) {
            $out['reason'] = 'This workspace has no member for the rule to act as.';

            return $out;
        }

        if ($dryRun) {
            return $out;
        }

        return $this->act($workspace, $actor, $row, $rule, $out);
    }

    /**
     * Sweep the uncleared feed. Order matters: oldest rows first, so a month that
     * was never touched is closed from its beginning rather than in patches.
     *
     * @return array{scanned: int, matched: int, ignored: int, skipped: list<array<string, mixed>>, rule_ids: list<int>}
     */
    public function sweep(
        SuiteWorkspace $workspace,
        ?SuiteMember $actor,
        ?BankAccount $account = null,
        int $limit = 500,
        bool $dryRun = false,
    ): array {
        $rows = BankTransaction::query()
            ->where('workspace_id', $workspace->id)
            ->where('status', BankTransaction::STATUS_UNCLEARED)
            ->when($account !== null, fn ($query) => $query->where('bank_account_id', $account->id))
            ->orderBy('occurred_on')
            ->orderBy('id')
            ->limit(max(1, min(2000, $limit)))
            ->get();

        $matched = 0;
        $ignored = 0;
        $skipped = [];
        $ruleIds = [];

        foreach ($rows as $row) {
            $result = $this->apply($workspace, $actor, $row, $dryRun);

            if ($result['rule'] === null) {
                continue;
            }

            $ruleIds[] = (int) $result['rule']->id;

            if ($result['reason'] !== null) {
                $skipped[] = ['id' => (int) $row->id, 'rule' => $result['rule']->name, 'reason' => $result['reason']];

                continue;
            }

            $result['action'] === BankRule::ACTION_IGNORE ? $ignored++ : $matched++;
        }

        return [
            'scanned' => $rows->count(),
            'matched' => $matched,
            'ignored' => $ignored,
            'skipped' => $skipped,
            'rule_ids' => array_values(array_unique($ruleIds)),
        ];
    }

    /**
     * @param  array<string, mixed>  $out
     * @return array<string, mixed>
     */
    private function act(SuiteWorkspace $workspace, ?SuiteMember $actor, BankTransaction $row, BankRule $rule, array $out): array
    {
        $amount = abs((int) $row->amount);

        return BusinessSchema::transaction(function () use ($workspace, $actor, $row, $rule, $out, $amount): array {
            if ($rule->action === BankRule::ACTION_IGNORE) {
                $result = $this->bank->match($workspace, $this->actorOrFail($actor), $row, 'ignore');

                return $this->finish($out, $row, $rule, $result['row'], null, null);
            }

            if ($rule->action === BankRule::ACTION_PARTY) {
                $party = $rule->party ?? Party::query()->where('workspace_id', $workspace->id)->find($rule->party_id);

                if ($party === null) {
                    $out['reason'] = 'The contact the rule names no longer exists.';
                    $out['rule'] = null;

                    return $out;
                }

                $result = $this->bank->match($workspace, $this->actorOrFail($actor), $row, 'party', ['party_id' => $party->id]);

                return $this->finish($out, $row, $rule, $result['row'], null, $result['payment']);
            }

            if ($rule->action === BankRule::ACTION_DOCUMENT) {
                $document = $this->findDocument($workspace, $row);

                if ($document === null) {
                    $out['reason'] = 'No open invoice or bill carries this reference.';
                    $out['rule'] = null;

                    return $out;
                }

                $result = $this->bank->match($workspace, $this->actorOrFail($actor), $row, 'document', ['document_id' => $document->id]);

                return $this->finish($out, $row, $rule, $result['row'], $document, $result['payment']);
            }

            // expense / income: raise the document the row is payment for, then
            // settle it through the same matching path a person would use.
            $kind = $rule->action === BankRule::ACTION_EXPENSE ? Document::KIND_BILL : Document::KIND_INVOICE;
            $party = $rule->party ?? Party::query()->where('workspace_id', $workspace->id)->find($rule->party_id);

            if ($party === null) {
                $out['reason'] = 'The rule needs a contact to raise the document for.';
                $out['rule'] = null;

                return $out;
            }

            $document = $this->documents->create($workspace, $actor, [
                'kind' => $kind,
                'party_id' => $party->id,
                'issue_date' => $row->occurred_on?->toDateString(),
                'reference' => $row->reference ?: $row->description,
                'notes' => 'Raised by banking rule '.$rule->name,
            ], [[
                'description' => $row->description ?: ($kind === Document::KIND_BILL ? 'Bank expense' : 'Bank income'),
                'quantity' => 1,
                'unit_price' => $amount,
                'expense_account_id' => $rule->account_id,
            ]]);

            $document = $this->documents->issue($workspace, $document, $actor?->user_id);

            $result = $this->bank->match($workspace, $this->actorOrFail($actor), $row, 'document', ['document_id' => $document->id]);

            return $this->finish($out, $row, $rule, $result['row'], $result['row']->matchedDocument ?? $document, $result['payment']);
        });
    }

    /**
     * @param  array<string, mixed>  $out
     * @return array<string, mixed>
     */
    private function finish(array $out, BankTransaction $row, BankRule $rule, BankTransaction $fresh, ?Document $document, ?Payment $payment): array
    {
        $rule->forceFill([
            'applied_count' => (int) $rule->applied_count + 1,
            'last_applied_at' => now(),
        ])->save();

        // The rule id rides on the row so reconciliation can always answer
        // "who decided this?" — the machine, and which rule of the machine's.
        $fresh->forceFill(['rule_id' => $rule->id])->save();

        return [
            ...$out,
            'row' => $fresh->fresh(),
            'document' => $document,
            'payment' => $payment,
            'reason' => null,
        ];
    }

    private function findRule(SuiteWorkspace $workspace, BankTransaction $row): ?BankRule
    {
        $rules = BankRule::query()
            ->where('workspace_id', $workspace->id)
            ->where('is_active', true)
            ->orderBy('priority')
            ->orderBy('id')
            ->get();

        foreach ($rules as $rule) {
            if ($rule->bank_account_id !== null && (int) $rule->bank_account_id !== (int) $row->bank_account_id) {
                continue;
            }

            if ($this->matches($rule, $row)) {
                return $rule;
            }
        }

        return null;
    }

    private function matches(BankRule $rule, BankTransaction $row): bool
    {
        $conditions = (array) ($rule->conditions ?? []);

        if ($conditions === []) {
            return false;
        }

        foreach ($conditions as $condition) {
            $hit = $rule->matches((array) $condition, $row);

            if ($rule->match_all && ! $hit) {
                return false;
            }

            if (! $rule->match_all && $hit) {
                return true;
            }
        }

        return (bool) $rule->match_all;
    }

    /**
     * The invoice or bill whose number or reference the bank actually quoted.
     */
    private function findDocument(SuiteWorkspace $workspace, BankTransaction $row): ?Document
    {
        $needles = array_values(array_filter(array_map(
            static fn (?string $text): string => mb_strtolower(trim((string) $text)),
            [$row->reference, $row->description],
        )));

        if ($needles === []) {
            return null;
        }

        $documents = Document::query()
            ->where('workspace_id', $workspace->id)
            ->whereIn('kind', [...Document::RECEIVABLE_KINDS, ...Document::PAYABLE_KINDS])
            ->open()
            ->where('balance', '>', 0)
            ->limit(500)
            ->get();

        foreach ($documents as $document) {
            foreach ([$document->number, $document->reference] as $candidate) {
                $candidate = mb_strtolower(trim((string) $candidate));

                if ($candidate !== '' && in_array($candidate, $needles, true)) {
                    return $document;
                }
            }
        }

        return null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function cleanConditions(mixed $conditions): array
    {
        $clean = [];

        foreach (array_values((array) $conditions) as $index => $condition) {
            $condition = (array) $condition;
            $field = (string) ($condition['field'] ?? '');
            $operator = (string) ($condition['operator'] ?? '');

            if (! in_array($field, BankRule::FIELDS, true)) {
                throw ValidationException::withMessages(["conditions.{$index}.field" => ['A rule may read description, reference, amount, source, date or account.']]);
            }

            if (! in_array($operator, BankRule::OPERATORS, true)) {
                throw ValidationException::withMessages(["conditions.{$index}.operator" => ['Unknown operator for this condition.']]);
            }

            $value = $condition['value'] ?? null;

            if ($value === null || $value === '') {
                throw ValidationException::withMessages(["conditions.{$index}.value" => ['A condition has to compare against something.']]);
            }

            $clean[] = [
                'field' => $field,
                'operator' => $operator,
                'value' => is_array($value) ? $value : mb_substr(trim((string) $value), 0, 120),
                'value2' => isset($condition['value2']) && $condition['value2'] !== ''
                    ? mb_substr(trim((string) $condition['value2']), 0, 120)
                    : null,
            ];

            if (count($clean) >= self::MAX_CONDITIONS) {
                break;
            }
        }

        return $clean;
    }

    private function accountFor(SuiteWorkspace $workspace, string $action, mixed $id): ?int
    {
        if (! in_array($action, [BankRule::ACTION_EXPENSE, BankRule::ACTION_INCOME], true)) {
            return null;
        }

        $account = Account::query()->where('workspace_id', $workspace->id)->whereKey((int) $id)->first();

        if ($account === null || $account->is_archived) {
            throw ValidationException::withMessages(['account_id' => ['Choose which of your own accounts this rule spends from or earns into.']]);
        }

        $wanted = $action === BankRule::ACTION_EXPENSE ? Account::TYPE_EXPENSE : Account::TYPE_INCOME;

        if ($account->type !== $wanted) {
            throw ValidationException::withMessages(['account_id' => ['An '.strtolower($action).' rule needs a '.strtolower($wanted).' account.']]);
        }

        return (int) $account->id;
    }

    private function partyFor(SuiteWorkspace $workspace, string $action, mixed $id): ?int
    {
        $needsParty = in_array($action, [BankRule::ACTION_PARTY, BankRule::ACTION_EXPENSE, BankRule::ACTION_INCOME], true);
        $id = (int) $id;

        if ($id <= 0) {
            if ($needsParty) {
                throw ValidationException::withMessages(['party_id' => ['Choose the contact this rule books against.']]);
            }

            return null;
        }

        $party = Party::query()->where('workspace_id', $workspace->id)->whereKey($id)->first();

        if ($party === null) {
            throw ValidationException::withMessages(['party_id' => ['No such contact in this workspace.']]);
        }

        $kind = match ($action) {
            BankRule::ACTION_EXPENSE => Party::KIND_VENDOR,
            BankRule::ACTION_INCOME => Party::KIND_CUSTOMER,
            default => null,
        };

        if ($kind !== null && ! $party->trades($kind)) {
            throw ValidationException::withMessages(['party_id' => [$party->name.' is only a '.$party->kind.'.']]);
        }

        return (int) $party->id;
    }

    private function bankAccountFor(SuiteWorkspace $workspace, mixed $id): ?int
    {
        $id = (int) $id;

        if ($id <= 0) {
            return null;
        }

        $account = BankAccount::query()->where('workspace_id', $workspace->id)->whereKey($id)->first();

        if ($account === null) {
            throw ValidationException::withMessages(['bank_account_id' => ['No such bank account in this workspace.']]);
        }

        return (int) $account->id;
    }

    private function ownerMember(SuiteWorkspace $workspace): ?SuiteMember
    {
        return SuiteMember::query()
            ->where('workspace_id', $workspace->id)
            ->where('role', SuiteMember::ROLE_OWNER)
            ->orderBy('id')
            ->first();
    }

    private function actorOrFail(?SuiteMember $actor): SuiteMember
    {
        if ($actor === null) {
            throw ValidationException::withMessages(['row' => ['This workspace has no member for the rule to act as.']]);
        }

        return $actor;
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(BankRule $rule): array
    {
        return [
            'id' => (int) $rule->id,
            'name' => $rule->name,
            'action' => $rule->action,
            'priority' => (int) $rule->priority,
        ];
    }
}
