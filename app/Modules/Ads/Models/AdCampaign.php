<?php

namespace App\Modules\Ads\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

class AdCampaign extends Model
{
    public const SLOT_MINI_APPS = 'mini_apps';

    public const STATUS_PENDING = 'pending';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_PAUSED = 'paused';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_REJECTED = 'rejected';

    public const AUDIENCE_EVERYONE = 'everyone';

    public const AUDIENCE_ACTIVE = 'active';

    public const AUDIENCE_ENGAGED = 'engaged';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'slot',
        'size',
        'headline',
        'tagline',
        'image_path',
        'link_url',
        'duration_days',
        'target_location',
        'target_audience',
        'budget',
        'cpm',
        'spent',
        'impressions_count',
        'reach_count',
        'clicks_count',
        'status',
        'starts_at',
        'ends_at',
        'paused_at',
        'reviewed_at',
        'reviewed_by',
        'review_note',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'budget' => 'integer',
            'cpm' => 'integer',
            'spent' => 'integer',
            'duration_days' => 'integer',
            'impressions_count' => 'integer',
            'reach_count' => 'integer',
            'clicks_count' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'paused_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function viewers(): HasMany
    {
        return $this->hasMany(AdViewer::class);
    }

    public function dailyMetrics(): HasMany
    {
        return $this->hasMany(AdDailyMetric::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function scopeDeliverable(Builder $query): Builder
    {
        $now = now();

        return $query->where('status', self::STATUS_ACTIVE)
            ->where('starts_at', '<=', $now)
            ->where('ends_at', '>=', $now)
            ->whereColumn('spent', '<', 'budget')
            ->whereHas('user', fn (Builder $query) => $query
                ->whereNull('banned_at')
                ->whereNull('deactivated_at'));
    }

    public function isDeliverable(): bool
    {
        return $this->status === self::STATUS_ACTIVE
            && $this->spent < $this->budget
            && $this->starts_at !== null
            && $this->starts_at->isPast()
            && $this->ends_at !== null
            && $this->ends_at->isFuture();
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isPaused(): bool
    {
        return $this->status === self::STATUS_PAUSED;
    }

    public function remainingBudget(): int
    {
        return max(0, (int) $this->budget - (int) $this->spent);
    }

    public function engagementRate(): float
    {
        $impressions = (int) $this->impressions_count;

        if ($impressions === 0) {
            return 0.0;
        }

        return round($this->clicks_count / $impressions * 100, 2);
    }

    public function imageUrl(): ?string
    {
        if ($this->image_path === null || $this->image_path === '') {
            return null;
        }

        return Storage::disk((string) config('atutu.ads.image_disk', 'public'))
            ->url($this->image_path);
    }
}
