<?php

namespace App\Modules\Meetup\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

class MeetupEvent extends Model
{
    use SoftDeletes;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_CANCELLED = 'cancelled';

    /**
     * @var list<string>
     */
    public const STATUSES = [self::STATUS_DRAFT, self::STATUS_PUBLISHED, self::STATUS_CANCELLED];

    public const MODE_IN_PERSON = 'in_person';

    public const MODE_ONLINE = 'online';

    public const MODE_EITHER = 'either';

    /**
     * @var list<string>
     */
    public const MODES = [self::MODE_IN_PERSON, self::MODE_ONLINE, self::MODE_EITHER];

    /** Myanmar is the only zone these gatherings are scheduled in, so it is the safe default. */
    public const FALLBACK_TIMEZONE = 'Asia/Yangon';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'group_id',
        'organizer_user_id',
        'title',
        'title_myanmar',
        'description',
        'category',
        'starts_at',
        'ends_at',
        'timezone',
        'mode',
        'online_url',
        'venue_name',
        'venue_address',
        'city',
        'latitude',
        'longitude',
        'capacity',
        'max_guests_per_member',
        'cover_image',
        'contact_note',
        'ticket_event_id',
        'status',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'latitude' => 'float',
            'longitude' => 'float',
            'is_featured' => 'boolean',
        ];
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(MeetupGroup::class, 'group_id');
    }

    public function organizer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'organizer_user_id');
    }

    public function responses(): HasMany
    {
        return $this->hasMany(MeetupEventResponse::class, 'event_id');
    }

    public function posts(): HasMany
    {
        return $this->hasMany(MeetupPost::class, 'event_id');
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PUBLISHED);
    }

    /**
     * The discover feed shows what a member can still act on, plus a tail of recent
     * gatherings so a group page does not look abandoned between events.
     */
    public function scopeUpcoming(Builder $query): Builder
    {
        return $query->where('starts_at', '>=', Carbon::now()->subHours(6));
    }

    public function isPast(): bool
    {
        return $this->starts_at->isPast() && ($this->ends_at ?? $this->starts_at->copy()->addHour())->isPast();
    }

    /**
     * Capacity is a soft ceiling: an organiser who wants more people than the room
     * holds still has to be able to see who asked, so the overflow waits instead of
     * being rejected at the door.
     */
    public function isFull(): bool
    {
        return $this->capacity !== null && $this->attendees_count >= $this->capacity;
    }

    public function spotsLeft(): ?int
    {
        return $this->capacity === null
            ? null
            : max(0, $this->capacity - $this->attendees_count);
    }

    public function acceptResponses(): bool
    {
        return $this->status === self::STATUS_PUBLISHED && ! $this->isPast();
    }

    /**
     * When the last person can still change their mind — an hour before an online
     * meetup starts, so a cancelled event never pages someone mid-commute.
     */
    public function responseDeadline(): Carbon
    {
        return $this->starts_at->copy()->subHour();
    }
}
