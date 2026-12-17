<?php

namespace App\Modules\Accounting\Models;

use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * What one account was meant to do over a stretch of time.
 *
 * A budget is a promise about numbers, not a number itself: it never posts to the
 * ledger, and deleting one changes nothing that has already been booked. The
 * monthly split is kept in `accounting_budget_lines` when a workspace plans
 * month by month; otherwise the period amount is spread evenly, which is what a
 * shop that plans a year means when it says 120,000.
 */
class Budget extends Model
{
    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'accounting_budgets';

    protected $fillable = [
        'workspace_id',
        'account_id',
        'period_start',
        'period_end',
        'amount',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'period_start' => 'date',
            'period_end' => 'date',
            'amount' => 'integer',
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

    public function lines(): HasMany
    {
        return $this->hasMany(BudgetLine::class, 'budget_id');
    }

    public function scopeBetween(Builder $query, Carbon $from, Carbon $to): Builder
    {
        // Overlapping rather than contained: a plan for the whole year still says
        // something about the quarter being read.
        return $query->where('period_start', '<=', $to->toDateString())
            ->where('period_end', '>=', $from->toDateString());
    }

    /**
     * The months the plan covers, first day first. A period that does not start on
     * the first still owns that month, because a budget is read monthly and a
     * partial month is planned in full.
     *
     * @return list<Carbon>
     */
    public function months(): array
    {
        $months = [];
        $cursor = $this->period_start->copy()->startOfMonth();
        $last = $this->period_end->copy()->startOfMonth();

        while ($cursor->lte($last)) {
            $months[] = $cursor->copy();
            $cursor->addMonthNoOverflow();
        }

        return $months;
    }

    /**
     * The plan for one month, in the whole kyats the ledger counts in. A budget
     * that was split month by month says so: a month with no line is a month the
     * workspace planned nothing for, not a month to be quietly filled in.
     */
    public function monthAmount(Carbon $month): int
    {
        $key = $month->copy()->startOfMonth()->toDateString();
        $lines = $this->relationLoaded('lines') ? $this->lines : $this->lines()->get();

        if ($lines->isNotEmpty()) {
            $line = $lines->first(static fn (BudgetLine $row): bool => $row->month?->toDateString() === $key);

            return (int) ($line?->amount ?? 0);
        }

        $months = $this->months();

        return $months === [] ? 0 : (int) round((int) $this->amount / count($months));
    }
}
