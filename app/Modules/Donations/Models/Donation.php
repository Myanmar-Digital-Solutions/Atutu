<?php

namespace App\Modules\Donations\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Donation extends Model
{
    public const STATUS_COMPLETED = 'completed';

    public const STATUS_REFUNDED = 'refunded';

    /**
     * @var list<string>
     */
    public const STATUSES = [
        self::STATUS_COMPLETED,
        self::STATUS_REFUNDED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'reference',
        'donation_campaign_id',
        'user_id',
        'recurring_plan_id',
        'amount',
        'currency',
        'message',
        'anonymous',
        'status',
        'refunded_at',
        'refunded_by',
        'refund_reason',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'anonymous' => 'boolean',
            'refunded_at' => 'datetime',
        ];
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(DonationCampaign::class, 'donation_campaign_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function refundedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'refunded_by');
    }

    public function recurringPlan(): BelongsTo
    {
        return $this->belongsTo(DonationRecurringPlan::class, 'recurring_plan_id');
    }

    public function scopeCompleted(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_COMPLETED);
    }

    public function isRefunded(): bool
    {
        return $this->status === self::STATUS_REFUNDED;
    }
}
