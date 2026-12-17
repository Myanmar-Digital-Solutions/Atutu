<?php

namespace App\Modules\Accounting\Models;

use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A tax the workspace charges or pays, and the liability account it lands in.
 */
class TaxRate extends Model
{
    public const APPLIES_SALES = 'sales';

    public const APPLIES_PURCHASES = 'purchases';

    public const APPLIES_BOTH = 'both';

    public const APPLIES = [self::APPLIES_SALES, self::APPLIES_PURCHASES, self::APPLIES_BOTH];

    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'accounting_tax_rates';

    protected $fillable = [
        'workspace_id',
        'name',
        'rate_percent',
        'applies_to',
        'account_id',
        'is_default',
    ];

    protected function casts(): array
    {
        return [
            'rate_percent' => 'decimal:3',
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

    public function appliesTo(string $side): bool
    {
        return $this->applies_to === self::APPLIES_BOTH || $this->applies_to === $side;
    }

    /**
     * Tax on a net amount, rounded down to the ATT like every other Atutu split.
     */
    public function taxOn(int $amount): int
    {
        return (int) floor($amount * (float) $this->rate_percent / 100);
    }
}
