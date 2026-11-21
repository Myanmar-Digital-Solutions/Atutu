<?php

namespace App\Modules\Donations\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DonationCampaign extends Model
{
    public const CATEGORY_COMMUNITY = 'community';

    public const CATEGORY_EDUCATION = 'education';

    public const CATEGORY_HEALTH = 'health';

    public const CATEGORY_DISASTER_RELIEF = 'disaster_relief';

    public const CATEGORY_ENVIRONMENT = 'environment';

    public const CATEGORY_ANIMALS = 'animals';

    public const CATEGORY_OTHER = 'other';

    public const CATEGORIES = [
        self::CATEGORY_COMMUNITY,
        self::CATEGORY_EDUCATION,
        self::CATEGORY_HEALTH,
        self::CATEGORY_DISASTER_RELIEF,
        self::CATEGORY_ENVIRONMENT,
        self::CATEGORY_ANIMALS,
        self::CATEGORY_OTHER,
    ];

    public const STATE_ACTIVE = 'active';

    public const STATE_PAUSED = 'paused';

    public const STATE_CLOSED = 'closed';

    public const STATE_ENDED = 'ended';

    public const STATE_DRAFT = 'draft';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'title',
        'slug',
        'organization',
        'category',
        'description',
        'image_url',
        'goal_amount',
        'currency',
        'ends_at',
        'paused_at',
        'closed_at',
        'halfway_notified_at',
        'goal_reached_at',
        'created_by',
        'is_featured',
        'is_active',
        'position',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'goal_amount' => 'integer',
            'ends_at' => 'datetime',
            'paused_at' => 'datetime',
            'closed_at' => 'datetime',
            'halfway_notified_at' => 'datetime',
            'goal_reached_at' => 'datetime',
            'is_featured' => 'boolean',
            'is_active' => 'boolean',
            'position' => 'integer',
        ];
    }

    public function donations(): HasMany
    {
        return $this->hasMany(Donation::class);
    }

    public function updates(): HasMany
    {
        return $this->hasMany(DonationCampaignUpdate::class);
    }

    public function recurringPlans(): HasMany
    {
        return $this->hasMany(DonationRecurringPlan::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopeVisible(Builder $query): Builder
    {
        return $query->where('is_active', true)
            ->whereNull('paused_at')
            ->whereNull('closed_at')
            ->where(fn (Builder $query) => $query
                ->whereNull('ends_at')
                ->orWhere('ends_at', '>=', now()));
    }

    public function scopeAcceptingDonations(Builder $query): Builder
    {
        return $query->visible();
    }

    public function isPaused(): bool
    {
        return $this->paused_at !== null;
    }

    public function isClosed(): bool
    {
        return $this->closed_at !== null || ! (bool) $this->is_active;
    }

    public function hasEnded(): bool
    {
        return $this->ends_at !== null && $this->ends_at->isPast();
    }

    public function isOpen(): bool
    {
        return (bool) $this->is_active
            && ! $this->isPaused()
            && $this->closed_at === null
            && ! $this->hasEnded();
    }

    public function state(): string
    {
        return match (true) {
            $this->isClosed() => self::STATE_CLOSED,
            $this->isPaused() => self::STATE_PAUSED,
            $this->hasEnded() => self::STATE_ENDED,
            default => self::STATE_ACTIVE,
        };
    }

    public function goalReached(): bool
    {
        return (int) $this->goal_amount > 0 && $this->goal_reached_at !== null;
    }
}
