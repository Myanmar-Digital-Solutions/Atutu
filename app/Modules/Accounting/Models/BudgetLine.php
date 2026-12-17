<?php

namespace App\Modules\Accounting\Models;

use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One month of a budget.
 *
 * `month` is always the first day of the month it plans, so a report can line the
 * months up against the ledger without working out which day a workspace meant.
 */
class BudgetLine extends Model
{
    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'accounting_budget_lines';

    protected $fillable = [
        'budget_id',
        'month',
        'amount',
    ];

    protected function casts(): array
    {
        return [
            'month' => 'date',
            'amount' => 'integer',
        ];
    }

    public function budget(): BelongsTo
    {
        return $this->belongsTo(Budget::class, 'budget_id');
    }
}
