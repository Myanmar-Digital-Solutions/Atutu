<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Models\Account;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Validation\ValidationException;

/**
 * The chart of accounts every workspace starts from, and the only place that
 * knows its default codes.
 *
 * Opening Books seeds this list rather than asking a merchant to build a ledger
 * from nothing; the codes are stable because documents post against them.
 */
class ChartOfAccounts
{
    public const CASH = '1000';

    public const WALLET = '1010';

    public const BANK = '1100';

    public const RECEIVABLE = '1200';

    public const INVENTORY = '1300';

    public const PAYABLE = '2000';

    public const TAX_PAYABLE = '2100';

    public const ADVANCES = '2200';

    public const EQUITY = '3000';

    public const OPENING_EQUITY = '3100';

    public const REVENUE = '4000';

    public const OTHER_INCOME = '4100';

    public const RETURNS = '4900';

    public const COGS = '5000';

    public const PLATFORM_FEES = '5100';

    public const BANK_CHARGES = '5200';

    public const SALARIES = '5300';

    public const RENT = '5400';

    public const UTILITIES = '5500';

    public const ADVERTISING = '5600';

    public const OTHER_EXPENSE = '5900';

    public const SUSPENSE = '9990';

    /**
     * @var list<array{0: string, 1: string, 2: string, 3: string, 4: bool}>
     */
    public const TEMPLATE = [
        [self::CASH, 'Cash on Hand', Account::TYPE_ASSET, 'current_asset', true],
        [self::WALLET, 'Atutu Wallet', Account::TYPE_ASSET, 'current_asset', true],
        [self::BANK, 'Bank Account', Account::TYPE_ASSET, 'current_asset', true],
        [self::RECEIVABLE, 'Accounts Receivable', Account::TYPE_ASSET, 'receivable', true],
        [self::INVENTORY, 'Inventory', Account::TYPE_ASSET, 'current_asset', true],
        [self::PAYABLE, 'Accounts Payable', Account::TYPE_LIABILITY, 'payable', true],
        [self::TAX_PAYABLE, 'Sales Tax Payable', Account::TYPE_LIABILITY, 'tax', true],
        [self::ADVANCES, 'Customer Advances', Account::TYPE_LIABILITY, 'advance', true],
        [self::EQUITY, 'Owner Equity', Account::TYPE_EQUITY, 'equity', true],
        [self::OPENING_EQUITY, 'Opening Balance Equity', Account::TYPE_EQUITY, 'opening', true],
        [self::REVENUE, 'Sales Revenue', Account::TYPE_INCOME, 'revenue', true],
        [self::OTHER_INCOME, 'Other Income', Account::TYPE_INCOME, 'other_income', true],
        [self::RETURNS, 'Sales Returns and Allowances', Account::TYPE_INCOME, 'contra_revenue', true],
        [self::COGS, 'Cost of Goods Sold', Account::TYPE_EXPENSE, 'cogs', true],
        [self::PLATFORM_FEES, 'Atutu Platform Fees', Account::TYPE_EXPENSE, 'platform_fee', true],
        [self::BANK_CHARGES, 'Bank Charges', Account::TYPE_EXPENSE, 'expense', true],
        [self::SALARIES, 'Salaries and Wages', Account::TYPE_EXPENSE, 'expense', true],
        [self::RENT, 'Rent', Account::TYPE_EXPENSE, 'expense', true],
        [self::UTILITIES, 'Utilities', Account::TYPE_EXPENSE, 'expense', true],
        [self::ADVERTISING, 'Advertising', Account::TYPE_EXPENSE, 'expense', true],
        [self::OTHER_EXPENSE, 'Other Expenses', Account::TYPE_EXPENSE, 'expense', true],
        [self::SUSPENSE, 'Suspense', Account::TYPE_ASSET, 'suspense', true],
    ];

    /**
     * Make sure the workspace has a chart, and hand back code => id for it.
     *
     * A merchant may create their own account before Books opens, which would
     * otherwise be read as a chart already being in place; the default codes are
     * what documents post against, so the gaps are filled rather than trusted.
     *
     * @return array<string, int>
     */
    public function ensure(SuiteWorkspace $workspace): array
    {
        $existing = $this->map($workspace);

        if ($this->isComplete($existing)) {
            return $existing;
        }

        BusinessSchema::transaction(function () use ($workspace, $existing): void {
            $currency = $workspace->currencyCode();

            foreach (self::TEMPLATE as [$code, $name, $type, $subtype, $isSystem]) {
                if (isset($existing[$code])) {
                    continue;
                }

                Account::query()->insert([
                    'workspace_id' => $workspace->id,
                    'code' => $code,
                    'name' => $name,
                    'type' => $type,
                    'subtype' => $subtype,
                    // A contra account grows against its own type, so returns read as negative income.
                    'normal_balance' => str_starts_with($subtype, 'contra_')
                        ? (Account::normalBalanceFor($type) === Account::DEBIT ? Account::CREDIT : Account::DEBIT)
                        : Account::normalBalanceFor($type),
                    'currency' => $currency,
                    'is_system' => $isSystem,
                    'is_archived' => false,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });

        return $this->map($workspace);
    }

    /**
     * @return array<string, int>
     */
    public function map(SuiteWorkspace $workspace): array
    {
        return Account::query()
            ->where('workspace_id', $workspace->id)
            ->pluck('id', 'code')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    public function find(SuiteWorkspace $workspace, string $code): ?Account
    {
        return Account::query()
            ->where('workspace_id', $workspace->id)
            ->where('code', $code)
            ->first();
    }

    /**
     * A merchant's own account. System accounts are seeded, never hand-made, so
     * anything added here is by definition editable later.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function add(SuiteWorkspace $workspace, array $attributes): Account
    {
        $type = (string) ($attributes['type'] ?? Account::TYPE_EXPENSE);

        if (! in_array($type, Account::TYPES, true)) {
            throw ValidationException::withMessages(['type' => ['Choose asset, liability, equity, income or expense.']]);
        }

        $code = strtoupper(trim((string) ($attributes['code'] ?? '')));

        if ($code === '' || mb_strlen($code) > 16) {
            throw ValidationException::withMessages(['code' => ['Give the account a code of up to 16 characters.']]);
        }

        if (Account::query()->where('workspace_id', $workspace->id)->where('code', $code)->exists()) {
            throw ValidationException::withMessages(['code' => ['An account already uses code '.$code.'.']]);
        }

        $name = trim((string) ($attributes['name'] ?? ''));

        if ($name === '') {
            throw ValidationException::withMessages(['name' => ['An account needs a name.']]);
        }

        $normal = (string) ($attributes['normal_balance'] ?? '');

        return Account::query()->create([
            'workspace_id' => $workspace->id,
            'code' => $code,
            'name' => mb_substr($name, 0, 160),
            'type' => $type,
            'subtype' => $this->text($attributes['subtype'] ?? null, 40) ?? $type,
            'normal_balance' => in_array($normal, [Account::DEBIT, Account::CREDIT], true)
                ? $normal
                : Account::normalBalanceFor($type),
            'parent_id' => $this->parentId($workspace, $attributes['parent_id'] ?? null),
            'currency' => $workspace->currencyCode(),
            'is_system' => false,
            'is_archived' => false,
            'description' => $this->text($attributes['description'] ?? null, 300),
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(SuiteWorkspace $workspace, Account $account, array $attributes): Account
    {
        $this->assertEditable($account);

        if (array_key_exists('code', $attributes)) {
            $code = strtoupper(trim((string) $attributes['code']));
            $clash = Account::query()
                ->where('workspace_id', $account->workspace_id)
                ->where('code', $code)
                ->whereKeyNot($account->id)
                ->exists();

            if ($code === '' || $clash) {
                throw ValidationException::withMessages(['code' => ['Another account already uses that code.']]);
            }

            $account->code = $code;
        }

        if (array_key_exists('name', $attributes)) {
            $name = trim((string) $attributes['name']);

            if ($name === '') {
                throw ValidationException::withMessages(['name' => ['An account needs a name.']]);
            }

            $account->name = mb_substr($name, 0, 160);
        }

        if (array_key_exists('type', $attributes)) {
            $type = (string) $attributes['type'];

            if (! in_array($type, Account::TYPES, true)) {
                throw ValidationException::withMessages(['type' => ['Choose asset, liability, equity, income or expense.']]);
            }

            $account->type = $type;
            $account->normal_balance = Account::normalBalanceFor($type);
        }

        if (array_key_exists('subtype', $attributes)) {
            $account->subtype = $this->text($attributes['subtype'], 40) ?? $account->type;
        }

        if (array_key_exists('parent_id', $attributes)) {
            $account->parent_id = $this->parentId($workspace, $attributes['parent_id'], $account);
        }

        if (array_key_exists('description', $attributes)) {
            $account->description = $this->text($attributes['description'], 300);
        }

        if (array_key_exists('is_archived', $attributes)) {
            $account->is_archived = (bool) $attributes['is_archived'];
        }

        $account->save();

        return $account->fresh();
    }

    private function parentId(SuiteWorkspace $workspace, mixed $parentId, ?Account $except = null): ?int
    {
        $id = (int) $parentId;

        if ($id <= 0) {
            return null;
        }

        if ($except !== null && $id === (int) $except->id) {
            throw ValidationException::withMessages(['parent_id' => ['An account cannot sit inside itself.']]);
        }

        $found = Account::query()
            ->where('workspace_id', $workspace->id)
            ->whereKey($id)
            ->first();

        if ($found === null) {
            throw ValidationException::withMessages(['parent_id' => ['No such account in this workspace.']]);
        }

        return (int) $found->id;
    }

    /**
     * @param  array<string, int>  $codes
     */
    private function isComplete(array $codes): bool
    {
        foreach (self::TEMPLATE as [$code]) {
            if (! isset($codes[$code])) {
                return false;
            }
        }

        return true;
    }

    private function text(mixed $value, int $max): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    /**
     * A merchant may add accounts, never re-code a system one: documents and the
     * wallet bridge post against those codes.
     */
    public function assertEditable(Account $account): void
    {
        if ($account->is_system) {
            abort(422, 'A default Books account cannot be renamed or re-typed. Create your own account instead.');
        }
    }
}
