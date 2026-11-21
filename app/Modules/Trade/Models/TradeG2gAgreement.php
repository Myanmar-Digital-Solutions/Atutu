<?php

namespace App\Modules\Trade\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class TradeG2gAgreement extends Model
{
    use SoftDeletes;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_SUSPENDED = 'suspended';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_TERMINATED = 'terminated';

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_ACTIVE,
        self::STATUS_SUSPENDED,
        self::STATUS_EXPIRED,
        self::STATUS_TERMINATED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'number',
        'buyer_agency_org_id',
        'seller_agency_org_id',
        'title',
        'description',
        'currency',
        'currency_exponent',
        'ceiling_amount',
        'consumed_amount',
        'starts_at',
        'ends_at',
        'status',
        'version',
        'supersedes_agreement_id',
        'contract_id',
        'created_by',
        'buyer_approved_at',
        'buyer_approved_by',
        'seller_approved_at',
        'seller_approved_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'currency_exponent' => 'integer',
            'ceiling_amount' => 'integer',
            'consumed_amount' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'version' => 'integer',
            'buyer_approved_at' => 'datetime',
            'seller_approved_at' => 'datetime',
        ];
    }

    public function buyerAgency(): BelongsTo
    {
        return $this->belongsTo(TradeOrganization::class, 'buyer_agency_org_id');
    }

    public function sellerAgency(): BelongsTo
    {
        return $this->belongsTo(TradeOrganization::class, 'seller_agency_org_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(TradeContract::class, 'contract_id');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(TradeOrder::class, 'g2g_agreement_id');
    }

    public function remaining(): int
    {
        return max(0, (int) $this->ceiling_amount - (int) $this->consumed_amount);
    }

    public function isActive(): bool
    {
        if ($this->status !== self::STATUS_ACTIVE) {
            return false;
        }

        return $this->ends_at === null || $this->ends_at->isFuture();
    }
}
