<?php

namespace App\Modules\Expo\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

class ExpoAnnouncement extends Model
{
    public const KIND_INFO = 'info';

    public const KIND_SCHEDULE = 'schedule';

    public const KIND_SECURITY = 'security';

    public const KIND_TRANSPORT = 'transport';

    public const KIND_LOST_FOUND = 'lost_found';

    public const KIND_PROMO = 'promo';

    /**
     * @var list<string>
     */
    public const KINDS = [
        self::KIND_INFO,
        self::KIND_SCHEDULE,
        self::KIND_SECURITY,
        self::KIND_TRANSPORT,
        self::KIND_LOST_FOUND,
        self::KIND_PROMO,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'expo_event_id',
        'title',
        'title_myanmar',
        'body',
        'body_myanmar',
        'kind',
        'is_pinned',
        'is_urgent',
        'published_at',
        'author_user_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_pinned' => 'boolean',
            'is_urgent' => 'boolean',
            'published_at' => 'datetime',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(ExpoEvent::class, 'expo_event_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_user_id');
    }

    /**
     * An announcement with no publish time is a note the organiser is still writing.
     * Pinning pushes it above the rest without changing what "newest" means.
     */
    public function scopeVisible(Builder $query): Builder
    {
        return $query->whereNotNull('published_at')->where('published_at', '<=', Carbon::now(ExpoEvent::FALLBACK_TIMEZONE)->format('Y-m-d H:i:s'));
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderByDesc('is_pinned')->orderByDesc('published_at');
    }
}
