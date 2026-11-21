<?php

namespace App\Modules\Trade\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TradeRfqInvite extends Model
{
    public const STATUS_INVITED = 'invited';

    public const STATUS_VIEWED = 'viewed';

    public const STATUS_QUOTED = 'quoted';

    public const STATUS_DECLINED = 'declined';

    public const STATUSES = [
        self::STATUS_INVITED,
        self::STATUS_VIEWED,
        self::STATUS_QUOTED,
        self::STATUS_DECLINED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'rfq_id',
        'supplier_org_id',
        'invited_by',
        'status',
        'responded_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'responded_at' => 'datetime',
        ];
    }

    public function rfq(): BelongsTo
    {
        return $this->belongsTo(TradeRfq::class, 'rfq_id');
    }

    public function supplierOrg(): BelongsTo
    {
        return $this->belongsTo(TradeOrganization::class, 'supplier_org_id');
    }

    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }
}
