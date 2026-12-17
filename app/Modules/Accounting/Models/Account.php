<?php

namespace App\Modules\Accounting\Models;

use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One line of a workspace's chart of accounts.
 *
 * Balances are never stored: they are summed from journal lines on read, which is
 * what keeps a corrected journal from silently drifting the whole ledger.
 */
class Account extends Model
{
    public const TYPE_ASSET = 'asset';

    public const TYPE_LIABILITY = 'liability';

    public const TYPE_EQUITY = 'equity';

    public const TYPE_INCOME = 'income';

    public const TYPE_EXPENSE = 'expense';

    public const TYPES = [
        self::TYPE_ASSET,
        self::TYPE_LIABILITY,
        self::TYPE_EQUITY,
        self::TYPE_INCOME,
        self::TYPE_EXPENSE,
    ];

    public const DEBIT = 'debit';

    public const CREDIT = 'credit';

    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'accounting_accounts';

    protected $fillable = [
        'workspace_id',
        'code',
        'name',
        'type',
        'subtype',
        'normal_balance',
        'parent_id',
        'currency',
        'is_system',
        'is_archived',
        'description',
    ];

    protected function casts(): array
    {
        return [
            'is_system' => 'boolean',
            'is_archived' => 'boolean',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(JournalLine::class, 'account_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_archived', false);
    }

    /**
     * Assets and expenses grow on the debit side; the rest grow on the credit.
     */
    public static function normalBalanceFor(string $type): string
    {
        return in_array($type, [self::TYPE_ASSET, self::TYPE_EXPENSE], true)
            ? self::DEBIT
            : self::CREDIT;
    }

    public function increasesWith(): string
    {
        return $this->normal_balance === self::DEBIT ? self::DEBIT : self::CREDIT;
    }

    /**
     * The natural-signed balance: positive means the account holds what its name
     * says, so a credit balance on an asset (an overdraft) reads as negative.
     */
    public function signedBalance(int $debit, int $credit): int
    {
        return $this->normal_balance === self::DEBIT ? $debit - $credit : $credit - $debit;
    }

    /**
     * The balance as the report for its type reads it. A contra account carries
     * its own balance positively but subtracts from the group it belongs to, so
     * sales returns are negative income rather than a second lot of revenue.
     */
    public function signedForType(int $debit, int $credit): int
    {
        return self::normalBalanceFor((string) $this->type) === self::DEBIT
            ? $debit - $credit
            : $credit - $debit;
    }
}
