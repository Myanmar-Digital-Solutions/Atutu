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
 * A posting: one dated event split across at least two accounts.
 */
class Journal extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_POSTED = 'posted';

    public const STATUS_VOID = 'void';

    public const SOURCE_MANUAL = 'manual';

    public const SOURCE_INVOICE = 'invoice';

    public const SOURCE_BILL = 'bill';

    public const SOURCE_PAYMENT = 'payment';

    public const SOURCE_CREDIT_NOTE = 'credit_note';

    public const SOURCE_DEBIT_NOTE = 'debit_note';

    public const SOURCE_EXPENSE = 'expense';

    public const SOURCE_WALLET = 'wallet';

    public const SOURCE_BANK = 'bank';

    public const SOURCE_OPENING = 'opening';

    public const SOURCE_GOLD = 'gold';

    public const SOURCES = [
        self::SOURCE_MANUAL,
        self::SOURCE_INVOICE,
        self::SOURCE_BILL,
        self::SOURCE_PAYMENT,
        self::SOURCE_CREDIT_NOTE,
        self::SOURCE_DEBIT_NOTE,
        self::SOURCE_EXPENSE,
        self::SOURCE_WALLET,
        self::SOURCE_BANK,
        self::SOURCE_OPENING,
        self::SOURCE_GOLD,
    ];

    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'accounting_journals';

    protected $fillable = [
        'workspace_id',
        'posted_on',
        'reference',
        'memo',
        'status',
        'source',
        'source_key',
        'reverses_journal_id',
        'created_by',
        'posted_at',
    ];

    protected function casts(): array
    {
        return [
            'posted_on' => 'date',
            'posted_at' => 'datetime',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(JournalLine::class, 'journal_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function reversedBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_journal_id');
    }

    public function reversals(): HasMany
    {
        return $this->hasMany(self::class, 'reverses_journal_id');
    }

    public function scopePosted(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_POSTED);
    }

    public function isPosted(): bool
    {
        return $this->status === self::STATUS_POSTED;
    }

    /**
     * @return array{debit: int, credit: int}
     */
    public function totals(): array
    {
        $debit = 0;
        $credit = 0;

        foreach ($this->lines ?? $this->lines()->get() as $line) {
            $debit += (int) $line->debit;
            $credit += (int) $line->credit;
        }

        return ['debit' => $debit, 'credit' => $credit];
    }

    public function isBalanced(): bool
    {
        $totals = $this->totals();

        return $totals['debit'] === $totals['credit'] && $totals['debit'] > 0;
    }
}
