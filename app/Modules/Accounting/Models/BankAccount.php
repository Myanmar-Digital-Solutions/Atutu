<?php

namespace App\Modules\Accounting\Models;

use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A place money rests: a bank account, or the Atutu wallet itself.
 *
 * A wallet account is the bridge row — it carries `wallet_user_id` so Books can
 * follow the ledger's own movements without ever becoming the authority on them.
 */
class BankAccount extends Model
{
    public const KIND_BANK = 'bank';

    public const KIND_WALLET = 'wallet';

    public const KIND_CASH = 'cash';

    public const KIND_GATEWAY = 'gateway';

    public const KINDS = [self::KIND_BANK, self::KIND_WALLET, self::KIND_CASH, self::KIND_GATEWAY];

    public const STATUS_ACTIVE = 'active';

    public const STATUS_ARCHIVED = 'archived';

    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'accounting_bank_accounts';

    protected $fillable = [
        'workspace_id',
        'name',
        'bank_name',
        'account_number',
        'kind',
        'account_id',
        'wallet_user_id',
        'opening_balance',
        'opening_balance_on',
        'currency',
        'is_default',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'opening_balance' => 'integer',
            'opening_balance_on' => 'date',
            'is_default' => 'boolean',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'account_id');
    }

    public function walletUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'wallet_user_id');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(BankTransaction::class, 'bank_account_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    public function scopeWallets(Builder $query): Builder
    {
        return $query->where('kind', self::KIND_WALLET);
    }
}
