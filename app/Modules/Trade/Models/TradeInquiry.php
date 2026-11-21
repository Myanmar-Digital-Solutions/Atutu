<?php

namespace App\Modules\Trade\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TradeInquiry extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_DECLINED = 'declined';

    public const STATUS_CLOSED = 'closed';

    public const STATUS_CONVERTED = 'converted';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_ACCEPTED,
        self::STATUS_DECLINED,
        self::STATUS_CLOSED,
        self::STATUS_CONVERTED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'trade_listing_id',
        'user_id',
        'message',
        'quantity',
        'offered_price',
        'status',
        'organization_id',
        'rfq_id',
        'quote_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'offered_price' => 'integer',
        ];
    }

    public function listing(): BelongsTo
    {
        return $this->belongsTo(TradeListing::class, 'trade_listing_id');
    }

    public function buyer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(TradeOrganization::class, 'organization_id');
    }

    public function rfq(): BelongsTo
    {
        return $this->belongsTo(TradeRfq::class, 'rfq_id');
    }

    public function quote(): BelongsTo
    {
        return $this->belongsTo(TradeQuote::class, 'quote_id');
    }
}
