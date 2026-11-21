<?php

namespace App\Modules\Donations\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

class DonationRecurringPlan extends Model
{
    public const FREQUENCY_WEEKLY = 'weekly';

    public const FREQUENCY_MONTHLY = 'monthly';

    public const FREQUENCIES = [
        self::FREQUENCY_WEEKLY,
        self::FREQUENCY_MONTHLY,
    ];

    public const STATUS_ACTIVE = 'active';

    public const STATUS_PAUSED = 'paused';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_PAUSED,
        self::STATUS_CANCELLED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'donation_campaign_id',
        'amount',
        'currency',
        'frequency',
        'status',
        'anonymous',
        'message',
        'next_run_at',
        'last_run_at',
        'last_donation_id',
        'failures',
        'paused_at',
        'cancelled_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'anonymous' => 'boolean',
            'next_run_at' => 'datetime',
            'last_run_at' => 'datetime',
            'paused_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'failures' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(DonationCampaign::class, 'donation_campaign_id');
    }

    public function lastDonation(): BelongsTo
    {
        return $this->belongsTo(Donation::class, 'last_donation_id');
    }

    public function scopeDue(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE)
            ->where('next_run_at', '<=', now());
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function nextRunAfter(Carbon $base): Carbon
    {
        return match ($this->frequency) {
            self::FREQUENCY_WEEKLY => $base->copy()->addWeek(),
            default => $base->copy()->addMonthNoOverflow(),
        };
    }
}
