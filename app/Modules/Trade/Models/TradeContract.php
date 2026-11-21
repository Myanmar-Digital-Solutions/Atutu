<?php

namespace App\Modules\Trade\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TradeContract extends Model
{
    public const TYPE_SALES = 'sales';

    public const TYPE_FRAMEWORK = 'framework';

    public const TYPE_TENDER_AWARD = 'tender_award';

    public const TYPE_G2G = 'g2g';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PENDING_SIGNATURE = 'pending_signature';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_AMENDED = 'amended';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_TERMINATED = 'terminated';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'number',
        'type',
        'status',
        'buyer_org_id',
        'seller_org_id',
        'source_type',
        'source_id',
        'currency',
        'currency_exponent',
        'value',
        'starts_at',
        'ends_at',
        'terms',
        'buyer_signer_name',
        'buyer_signed_at',
        'buyer_signed_by',
        'seller_signer_name',
        'seller_signed_at',
        'seller_signed_by',
        'signature_hash',
        'file_path',
        'created_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'currency_exponent' => 'integer',
            'value' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'buyer_signed_at' => 'datetime',
            'seller_signed_at' => 'datetime',
        ];
    }

    public function buyerOrg(): BelongsTo
    {
        return $this->belongsTo(TradeOrganization::class, 'buyer_org_id');
    }

    public function sellerOrg(): BelongsTo
    {
        return $this->belongsTo(TradeOrganization::class, 'seller_org_id');
    }

    public function buyerSigner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'buyer_signed_by');
    }

    public function sellerSigner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'seller_signed_by');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(TradeOrder::class, 'contract_id');
    }

    public function isFullySigned(): bool
    {
        return $this->buyer_signed_at !== null && $this->seller_signed_at !== null;
    }
}
