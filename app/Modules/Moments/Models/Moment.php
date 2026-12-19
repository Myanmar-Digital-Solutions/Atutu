<?php

namespace App\Modules\Moments\Models;

use App\Modules\Bookings\Models\BookingEvent;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Moment extends Model
{
    use SoftDeletes;

    public const VISIBILITY_PUBLIC = 'public';

    public const VISIBILITY_PRIVATE = 'private';

    public const VISIBILITY_PARTIAL = 'partial';

    public const VISIBILITY_EXCLUDE = 'exclude';

    public const VISIBILITIES = [
        self::VISIBILITY_PUBLIC,
        self::VISIBILITY_PRIVATE,
        self::VISIBILITY_PARTIAL,
        self::VISIBILITY_EXCLUDE,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'booking_event_id',
        'body',
        'location_name',
        'location_lat',
        'location_lng',
        'visibility',
        'pinned_at',
        'reactions_count',
        'comments_count',
        'views_count',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'location_lat' => 'float',
            'location_lng' => 'float',
            'pinned_at' => 'datetime',
            'reactions_count' => 'integer',
            'comments_count' => 'integer',
            'views_count' => 'integer',
        ];
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function media(): HasMany
    {
        return $this->hasMany(MomentMedia::class)->orderBy('position')->orderBy('id');
    }

    public function audience(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'moment_audience')->withTimestamps();
    }

    public function reminders(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'moment_reminders')->withTimestamps();
    }

    public function mentions(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'moment_mentions')->withTimestamps();
    }

    public function reactions(): HasMany
    {
        return $this->hasMany(MomentReaction::class);
    }

    public function comments(): HasMany
    {
        return $this->hasMany(MomentComment::class);
    }

    public function views(): HasMany
    {
        return $this->hasMany(MomentView::class);
    }

    /**
     * The event this moment was posted from, which is what puts it on that event's
     * live wall rather than only in the general feed.
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(BookingEvent::class, 'booking_event_id');
    }

    public function scopeForEvent(Builder $query, int $eventId): Builder
    {
        return $query->where('booking_event_id', $eventId);
    }

    public function isPinned(): bool
    {
        return $this->pinned_at !== null;
    }
}
