<?php

namespace App\Modules\Trade\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TradeTenderBid extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_WITHDRAWN = 'withdrawn';

    public const STATUS_DISQUALIFIED = 'disqualified';

    public const STATUS_SHORTLISTED = 'shortlisted';

    public const STATUS_WON = 'won';

    public const STATUS_LOST = 'lost';

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_SUBMITTED,
        self::STATUS_WITHDRAWN,
        self::STATUS_DISQUALIFIED,
        self::STATUS_SHORTLISTED,
        self::STATUS_WON,
        self::STATUS_LOST,
    ];

    public const BOND_NONE = 'none';

    public const BOND_REQUIRED = 'required';

    public const BOND_SUBMITTED = 'submitted';

    public const BOND_VERIFIED = 'verified';

    public const BOND_REFUNDED = 'refunded';

    public const BOND_FORFEITED = 'forfeited';

    public const BOND_STATUSES = [
        self::BOND_NONE,
        self::BOND_REQUIRED,
        self::BOND_SUBMITTED,
        self::BOND_VERIFIED,
        self::BOND_REFUNDED,
        self::BOND_FORFEITED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tender_id',
        'supplier_org_id',
        'submitted_by',
        'status',
        'currency',
        'currency_exponent',
        'total_amount',
        'lead_time_days',
        'validity_days',
        'bid_bond_status',
        'technical_score',
        'financial_score',
        'total_score',
        'submitted_at',
        'opened_at',
        'withdrawn_at',
        'withdraw_reason',
        'notes',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'currency_exponent' => 'integer',
            'total_amount' => 'integer',
            'lead_time_days' => 'integer',
            'validity_days' => 'integer',
            'technical_score' => 'float',
            'financial_score' => 'float',
            'total_score' => 'float',
            'submitted_at' => 'datetime',
            'opened_at' => 'datetime',
            'withdrawn_at' => 'datetime',
        ];
    }

    public function tender(): BelongsTo
    {
        return $this->belongsTo(TradeTender::class, 'tender_id');
    }

    public function supplierOrg(): BelongsTo
    {
        return $this->belongsTo(TradeOrganization::class, 'supplier_org_id');
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(TradeTenderBidItem::class, 'bid_id');
    }

    public function evaluations(): HasMany
    {
        return $this->hasMany(TradeTenderEvaluation::class, 'bid_id');
    }
}
