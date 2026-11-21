<?php

namespace App\Modules\Bookings\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class BookingEvent extends Model
{
    public const CATEGORY_MUSIC = 'music';

    public const CATEGORY_ARTS = 'arts';

    public const CATEGORY_COMEDY = 'comedy';

    public const CATEGORY_SPORTS = 'sports';

    public const CATEGORY_CONFERENCE = 'conference';

    public const CATEGORY_FESTIVAL = 'festival';

    public const CATEGORY_WORKSHOP = 'workshop';

    public const CATEGORY_THEATRE = 'theatre';

    public const CATEGORY_COMMUNITY = 'community';

    public const CATEGORY_OTHER = 'other';

    public const CATEGORIES = [
        self::CATEGORY_MUSIC,
        self::CATEGORY_ARTS,
        self::CATEGORY_COMEDY,
        self::CATEGORY_SPORTS,
        self::CATEGORY_CONFERENCE,
        self::CATEGORY_FESTIVAL,
        self::CATEGORY_WORKSHOP,
        self::CATEGORY_THEATRE,
        self::CATEGORY_COMMUNITY,
        self::CATEGORY_OTHER,
    ];

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_ENDED = 'ended';

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_PUBLISHED,
        self::STATUS_CANCELLED,
        self::STATUS_ENDED,
    ];

    /** The broadcaster's feed is a page that embeds, not a file we serve. */
    public const STREAM_YOUTUBE = 'youtube';

    public const STREAM_FACEBOOK = 'facebook';

    public const STREAM_HLS = 'hls';

    public const STREAM_EMBED = 'embed';

    public const STREAM_KINDS = [
        self::STREAM_YOUTUBE,
        self::STREAM_FACEBOOK,
        self::STREAM_HLS,
        self::STREAM_EMBED,
    ];

    /** Who the broadcast deal lets watch. */
    public const LIVE_ACCESS_FREE = 'free';

    public const LIVE_ACCESS_TICKET = 'ticket';

    public const LIVE_ACCESS_MEMBERS = 'members';

    public const LIVE_ACCESS_LEVELS = [
        self::LIVE_ACCESS_FREE,
        self::LIVE_ACCESS_TICKET,
        self::LIVE_ACCESS_MEMBERS,
    ];

    public const LIVE_STATE_NONE = 'none';

    public const LIVE_STATE_SCHEDULED = 'scheduled';

    public const LIVE_STATE_LIVE = 'live';

    public const LIVE_STATE_REPLAY = 'replay';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'slug',
        'title',
        'description',
        'category',
        'cover_image_url',
        'images',
        'venue_name',
        'address',
        'city',
        'latitude',
        'longitude',
        'timezone',
        'starts_at',
        'ends_at',
        'doors_open_at',
        'organizer_name',
        'organizer_user_id',
        'status',
        'sales_start_at',
        'sales_end_at',
        'currency',
        'is_featured',
        'age_limit',
        'terms',
        'settled_at',
        'live_stream_url',
        'live_stream_kind',
        'broadcaster_name',
        'live_starts_at',
        'live_ends_at',
        'live_access',
        'live_chat_enabled',
        'live_replay_url',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'images' => 'array',
            'latitude' => 'float',
            'longitude' => 'float',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'doors_open_at' => 'datetime',
            'sales_start_at' => 'datetime',
            'sales_end_at' => 'datetime',
            'is_featured' => 'boolean',
            'age_limit' => 'integer',
            'settled_at' => 'datetime',
            'live_starts_at' => 'datetime',
            'live_ends_at' => 'datetime',
            'live_chat_enabled' => 'boolean',
        ];
    }

    public function ticketTypes(): HasMany
    {
        return $this->hasMany(BookingTicketType::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(BookingTicketOrder::class);
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(BookingTicket::class);
    }

    public function organizer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'organizer_user_id');
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PUBLISHED);
    }

    public function scopeUpcoming(Builder $query): Builder
    {
        return $query->where('starts_at', '>=', now());
    }

    public function isPublished(): bool
    {
        return $this->status === self::STATUS_PUBLISHED;
    }

    public function salesOpen(?Carbon $at = null): bool
    {
        $at ??= now();

        if (! $this->isPublished() || $this->starts_at->lte($at)) {
            return false;
        }

        if ($this->sales_start_at !== null && $at->lt($this->sales_start_at)) {
            return false;
        }

        return $this->sales_end_at === null || $at->lte($this->sales_end_at);
    }

    public function hasEnded(): bool
    {
        $end = $this->ends_at ?? $this->starts_at;

        return $end->lte(now());
    }

    public function isOrganizer(User $user): bool
    {
        return $this->organizer_user_id !== null
            && (int) $this->organizer_user_id === (int) $user->id;
    }

    /**
     * A stream the public may be told about. A draft event with a feed wired up is
     * still an internal rehearsal, so it must not leak the broadcaster's URL.
     */
    public function hasLiveStream(): bool
    {
        return filled($this->live_stream_url)
            && in_array($this->live_stream_kind, self::STREAM_KINDS, true);
    }

    /**
     * Where the viewer is in the broadcast, which the player and the wall both key
     * off rather than each guessing from the timestamps.
     *
     * Before the hall opens there is nothing to gate, so `scheduled` is honest about
     * a countdown; the replay stays available after the show because that is the
     * only content left worth selling a ticket for.
     */
    public function liveState(?Carbon $at = null): string
    {
        if (! $this->hasLiveStream()) {
            return self::LIVE_STATE_NONE;
        }

        $at ??= now();
        $start = $this->live_starts_at ?? $this->starts_at;
        $end = $this->live_ends_at ?? $this->ends_at;

        if ($at->lt($start)) {
            return self::LIVE_STATE_SCHEDULED;
        }

        if ($end === null || $at->lte($end)) {
            return self::LIVE_STATE_LIVE;
        }

        return filled($this->live_replay_url) ? self::LIVE_STATE_REPLAY : self::LIVE_STATE_NONE;
    }

    public function isLiveNow(?Carbon $at = null): bool
    {
        return $this->liveState($at) === self::LIVE_STATE_LIVE;
    }

    /**
     * Ticket-gated feeds are the point of an exclusive broadcast deal, so the
     * access level is data on the event rather than a decision the client makes.
     */
    public function liveIsGated(): bool
    {
        return $this->hasLiveStream() && $this->live_access !== self::LIVE_ACCESS_FREE;
    }
}
