<?php

namespace App\Modules\Accounting\Models;

use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A banking rule: when a statement row reads like this, do this with it.
 *
 * The vocabulary lives here because the API, the engine and the screen all have
 * to agree on what a condition may inspect and what an action may do — a rule
 * that could name an arbitrary column would be a way to read outside the
 * workspace through the back door.
 */
class BankRule extends Model
{
    public const ACTION_IGNORE = 'ignore';

    public const ACTION_PARTY = 'party';

    public const ACTION_DOCUMENT = 'document';

    public const ACTION_EXPENSE = 'expense';

    public const ACTION_INCOME = 'income';

    public const ACTIONS = [
        self::ACTION_IGNORE,
        self::ACTION_PARTY,
        self::ACTION_DOCUMENT,
        self::ACTION_EXPENSE,
        self::ACTION_INCOME,
    ];

    public const FIELDS = ['description', 'reference', 'amount', 'source', 'occurred_on', 'bank_account_id'];

    public const OPERATORS = [
        'contains',
        'not_contains',
        'starts_with',
        'equals',
        'not_equals',
        'greater_than',
        'less_than',
        'between',
    ];

    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'accounting_bank_rules';

    protected $fillable = [
        'workspace_id',
        'name',
        'bank_account_id',
        'match_all',
        'conditions',
        'action',
        'account_id',
        'party_id',
        'priority',
        'is_active',
        'applied_count',
        'last_applied_at',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'match_all' => 'boolean',
            'is_active' => 'boolean',
            'conditions' => 'array',
            'applied_count' => 'integer',
            'priority' => 'integer',
            'last_applied_at' => 'datetime',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class, 'bank_account_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'account_id');
    }

    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'party_id');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(BankTransaction::class, 'rule_id');
    }

    /**
     * Text rules are matched case-insensitively: a statement says "GOOGLE *RENT"
     * one week and "Google Rent" the next, and a merchant expects both to land.
     *
     * @param  array<string, mixed>  $condition
     */
    public function matches(array $condition, BankTransaction $row): bool
    {
        $field = (string) ($condition['field'] ?? '');
        $operator = (string) ($condition['operator'] ?? 'contains');
        $value = $condition['value'] ?? null;

        if (! in_array($field, self::FIELDS, true) || ! in_array($operator, self::OPERATORS, true)) {
            return false;
        }

        $actual = $row->getAttribute($field);

        if ($field === 'occurred_on') {
            $actual = $row->occurred_on?->toDateString();
        }

        if ($field === 'bank_account_id') {
            $actual = (string) $row->bank_account_id;
        }

        if ($field === 'amount') {
            return $this->matchesAmount((int) $actual, $operator, $value, $condition['value2'] ?? null);
        }

        $actual = mb_strtolower(trim((string) $actual));
        $expected = mb_strtolower(trim((string) $value));

        return match ($operator) {
            'contains' => $expected !== '' && str_contains($actual, $expected),
            'not_contains' => $expected !== '' && ! str_contains($actual, $expected),
            'starts_with' => $expected !== '' && str_starts_with($actual, $expected),
            'equals' => $actual === $expected,
            'not_equals' => $actual !== $expected,
            default => false,
        };
    }

    /**
     * @param  mixed  $value
     * @param  mixed  $second
     */
    private function matchesAmount(int $actual, string $operator, $value, $second): bool
    {
        if (in_array($operator, ['greater_than', 'less_than', 'equals', 'not_equals', 'between'], true)) {
            if ($value === null || $value === '') {
                return false;
            }
        }

        $target = (int) round((float) $value);

        return match ($operator) {
            'greater_than' => $actual > $target,
            'less_than' => $actual < $target,
            'equals' => $actual === $target,
            'not_equals' => $actual !== $target,
            'between' => $actual >= min($target, (int) round((float) $second))
                && $actual <= max($target, (int) round((float) $second)),
            default => false,
        };
    }
}
