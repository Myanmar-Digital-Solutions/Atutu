<?php

namespace App\Modules\Trade\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TradeDocument extends Model
{
    public const TYPE_OTHER = 'other';

    public const VISIBILITY_PARTIES = 'parties';

    public const VISIBILITY_BUYER = 'buyer';

    public const VISIBILITY_SELLER = 'seller';

    public const VISIBILITY_COMMITTEE = 'committee';

    public const VISIBILITY_ADMIN = 'admin';

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_EXPIRED = 'expired';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'order_id',
        'contract_id',
        'tender_id',
        'dispute_id',
        'organization_id',
        'uploaded_by',
        'type',
        'title',
        'disk',
        'file_path',
        'mime',
        'size_bytes',
        'checksum_sha256',
        'visibility',
        'status',
        'reviewed_by',
        'reviewed_at',
        'expires_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'reviewed_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(TradeOrder::class, 'order_id');
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(TradeContract::class, 'contract_id');
    }

    public function dispute(): BelongsTo
    {
        return $this->belongsTo(TradeDispute::class, 'dispute_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
