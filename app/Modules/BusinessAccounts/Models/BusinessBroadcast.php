<?php

namespace App\Modules\BusinessAccounts\Models;

use App\Modules\Shop\Models\Vendor;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BusinessBroadcast extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_SCHEDULED = 'scheduled';

    public const STATUS_SENT = 'sent';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_FAILED = 'failed';

    /**
     * @var list<string>
     */
    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_SCHEDULED,
        self::STATUS_SENT,
        self::STATUS_CANCELLED,
        self::STATUS_FAILED,
    ];

    public const AUDIENCE_CUSTOMERS = 'customers';

    public const AUDIENCE_RECENT_BUYERS = 'recent_buyers';

    public const AUDIENCE_TOP_BUYERS = 'top_buyers';

    /**
     * @var list<string>
     */
    public const AUDIENCES = [
        self::AUDIENCE_CUSTOMERS,
        self::AUDIENCE_RECENT_BUYERS,
        self::AUDIENCE_TOP_BUYERS,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'vendor_id',
        'user_id',
        'title',
        'body',
        'audience',
        'status',
        'filters',
        'audience_count',
        'sent_count',
        'scheduled_for',
        'sent_at',
        'cancelled_at',
        'failure_reason',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'audience_count' => 'integer',
            'sent_count' => 'integer',
            'filters' => 'array',
            'scheduled_for' => 'datetime',
            'sent_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isDraft(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    public function isScheduled(): bool
    {
        return $this->status === self::STATUS_SCHEDULED;
    }

    public function isEditable(): bool
    {
        return in_array($this->status, [self::STATUS_DRAFT, self::STATUS_SCHEDULED], true);
    }

    public function scopeDue(Builder $query): Builder
    {
        return $query
            ->where('status', self::STATUS_SCHEDULED)
            ->whereNotNull('scheduled_for')
            ->where('scheduled_for', '<=', now());
    }
}
