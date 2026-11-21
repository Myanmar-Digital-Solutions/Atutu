<?php

namespace App\Modules\Mingalarpar\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MarketRedemptionEvent extends Model
{
    protected $table = 'mingalarpar_market_redemption_events';

    public const EVENT_CREATED = 'created';

    public const EVENT_VALIDATED = 'validated';

    public const EVENT_BILL_SUBMITTED = 'bill_submitted';

    public const EVENT_BILL_APPROVED = 'bill_approved';

    public const EVENT_BILL_REJECTED = 'bill_rejected';

    public const EVENT_COMPLETED = 'completed';

    public const EVENT_EXPIRED = 'expired';

    public const EVENT_CANCELLED = 'cancelled';

    public const EVENT_VOIDED = 'voided';

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'redemption_id',
        'event',
        'actor_user_id',
        'metadata',
        'created_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'redemption_id' => 'integer',
            'actor_user_id' => 'integer',
            'metadata' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function redemption(): BelongsTo
    {
        return $this->belongsTo(MarketRedemption::class, 'redemption_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
