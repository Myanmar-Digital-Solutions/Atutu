<?php

namespace App\Modules\Trade\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TradeSampleRequest extends Model
{
    public const STATUS_REQUESTED = 'requested';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_SHIPPED = 'shipped';

    public const STATUS_DELIVERED = 'delivered';

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_REQUESTED,
        self::STATUS_APPROVED,
        self::STATUS_REJECTED,
        self::STATUS_SHIPPED,
        self::STATUS_DELIVERED,
        self::STATUS_ACCEPTED,
        self::STATUS_CANCELLED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'number',
        'buyer_org_id',
        'supplier_org_id',
        'product_id',
        'requested_by',
        'title',
        'quantity',
        'unit',
        'sample_price',
        'currency',
        'currency_exponent',
        'status',
        'shipping_address',
        'carrier',
        'tracking_number',
        'notes',
        'decided_at',
        'decided_by',
        'decision_note',
        'shipped_at',
        'delivered_at',
        'accepted_at',
        'cancelled_at',
        'cancel_reason',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'sample_price' => 'integer',
            'currency_exponent' => 'integer',
            'decided_at' => 'datetime',
            'shipped_at' => 'datetime',
            'delivered_at' => 'datetime',
            'accepted_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function buyerOrg(): BelongsTo
    {
        return $this->belongsTo(TradeOrganization::class, 'buyer_org_id');
    }

    public function supplierOrg(): BelongsTo
    {
        return $this->belongsTo(TradeOrganization::class, 'supplier_org_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(TradeProduct::class, 'product_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', [
            self::STATUS_REQUESTED,
            self::STATUS_APPROVED,
            self::STATUS_SHIPPED,
            self::STATUS_DELIVERED,
        ]);
    }

    public function isOpen(): bool
    {
        return in_array($this->status, [
            self::STATUS_REQUESTED,
            self::STATUS_APPROVED,
            self::STATUS_SHIPPED,
            self::STATUS_DELIVERED,
        ], true);
    }
}
