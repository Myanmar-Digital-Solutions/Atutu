<?php

namespace App\Modules\Accounting\Models;

use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One tax period: the range, the figures as they stood when filed, the filing.
 *
 * Until it is filed the numbers are a live calculation the screen may show, but
 * they are not the merchant's position — `filed_on` and `reported_tax` are what
 * a tax authority was told, and they never change after the fact.
 */
class TaxPeriod extends Model
{
    public const STATUS_OPEN = 'open';

    public const STATUS_FILED = 'filed';

    public const STATUSES = [self::STATUS_OPEN, self::STATUS_FILED];

    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'accounting_tax_periods';

    protected $fillable = [
        'workspace_id',
        'start_on',
        'end_on',
        'output_tax',
        'input_tax',
        'net_due',
        'currency',
        'status',
        'filed_on',
        'filing_reference',
        'reported_tax',
        'filings',
        'notes',
        'created_by',
        'filed_by',
    ];

    protected function casts(): array
    {
        return [
            'start_on' => 'date',
            'end_on' => 'date',
            'output_tax' => 'integer',
            'input_tax' => 'integer',
            'net_due' => 'integer',
            'reported_tax' => 'integer',
            'filed_on' => 'date',
            'filings' => 'integer',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    public function filedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'filed_by');
    }

    public function isFiled(): bool
    {
        return $this->status === self::STATUS_FILED;
    }

    /**
     * Output tax collected minus input tax already paid. A negative answer is a
     * repayment position, not zero, and the screen must be able to tell them apart.
     */
    public static function netOf(int $outputTax, int $inputTax): int
    {
        return $outputTax - $inputTax;
    }
}
