<?php

namespace App\Modules\Shop\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A member's share link for one program. The token is what a buyer arrives
 * with, so it is the attribution record for every sale made through it.
 */
class ResellerLink extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_PAUSED = 'paused';

    public const CHANNEL_LINK = 'link';

    public const CHANNEL_CHAT = 'chat';

    public const CHANNEL_MOMENTS = 'moments';

    public const CHANNEL_OTHER = 'other';

    public const CHANNELS = [
        self::CHANNEL_LINK,
        self::CHANNEL_CHAT,
        self::CHANNEL_MOMENTS,
        self::CHANNEL_OTHER,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'reseller_program_id',
        'user_id',
        'status',
        'channel',
        'clicks_count',
        'sales_count',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'clicks_count' => 'integer',
            'sales_count' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $link): void {
            $link->uuid ??= (string) Str::ulid();
        });
    }

    public function program(): BelongsTo
    {
        return $this->belongsTo(ResellerProgram::class, 'reseller_program_id');
    }

    public function reseller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return HasMany<ResellerEarning>
     */
    public function earnings(): HasMany
    {
        return $this->hasMany(ResellerEarning::class, 'reseller_link_id');
    }

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_ACTIVE && $this->program?->isActive() === true;
    }

    public function scopeSelling(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    public function shareUrl(): string
    {
        $template = (string) config('atutu.shop.reseller.share_url', '{app_url}/web/?resell={token}');

        return str_replace(
            ['{app_url}', '{token}'],
            [rtrim((string) config('app.url'), '/'), (string) $this->uuid],
            $template,
        );
    }
}
