<?php

namespace App\Modules\Chat\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

class LocationShare extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_STOPPED = 'stopped';

    public const STATUS_EXPIRED = 'expired';

    public const AUDIENCE_CONVERSATION = 'conversation';

    public const AUDIENCE_SELECTED = 'selected';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'conversation_id',
        'message_id',
        'user_id',
        'source_type',
        'source_id',
        'label',
        'address',
        'latitude',
        'longitude',
        'accuracy_m',
        'heading',
        'speed_kph',
        'is_live',
        'audience',
        'visible_to',
        'status',
        'expires_at',
        'last_updated_at',
        'stopped_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
            'accuracy_m' => 'float',
            'heading' => 'float',
            'speed_kph' => 'float',
            'is_live' => 'boolean',
            'visible_to' => 'array',
            'expires_at' => 'datetime',
            'last_updated_at' => 'datetime',
            'stopped_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class, 'message_id');
    }

    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    public function updates(): HasMany
    {
        return $this->hasMany(LocationShareUpdate::class)->orderBy('id');
    }

    public function latestUpdate(): HasOne
    {
        return $this->hasOne(LocationShareUpdate::class)->latestOfMany();
    }

    /**
     * Shares that have not been stopped and, when live, have not expired yet.
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query
            ->where('status', self::STATUS_ACTIVE)
            ->where(function (Builder $inner): void {
                $inner->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now());
            });
    }

    public function isLive(): bool
    {
        return (bool) $this->is_live;
    }

    public function hasExpired(): bool
    {
        return $this->isLive()
            && $this->expires_at !== null
            && $this->expires_at->isPast();
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE && ! $this->hasExpired();
    }

    public function effectiveStatus(): string
    {
        return $this->status === self::STATUS_ACTIVE && $this->hasExpired()
            ? self::STATUS_EXPIRED
            : $this->status;
    }

    /**
     * @return list<int>
     */
    public function visibleToIds(): array
    {
        return array_values(array_map(
            'intval',
            (array) ($this->visible_to ?? []),
        ));
    }

    public function lastPointedAt(): ?Carbon
    {
        return $this->last_updated_at ?? $this->updated_at ?? $this->created_at;
    }
}
