<?php

namespace App\Modules\Expo\Models;

use App\Modules\Bookings\Models\BookingEvent;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class ExpoEvent extends Model
{
    /** Myanmar is the only zone this fair is held in, so it is also the safe default. */
    public const FALLBACK_TIMEZONE = 'Asia/Yangon';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_ENDED = 'ended';

    /**
     * @var list<string>
     */
    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_PUBLISHED,
        self::STATUS_CANCELLED,
        self::STATUS_ENDED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'slug',
        'name',
        'name_myanmar',
        'tagline',
        'description',
        'organizer_name',
        'organizer_user_id',
        'venue_name',
        'venue_address',
        'city',
        'latitude',
        'longitude',
        'starts_at',
        'ends_at',
        'daily_open_time',
        'daily_close_time',
        'timezone',
        'expected_visitors',
        'ticket_event_id',
        'hero_image_url',
        'theme_color',
        'entry_note',
        'contact_phone',
        'website',
        'highlights',
        'facilities',
        'travel',
        'faq',
        'status',
        'is_featured',
        'views_count',
        'published_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'highlights' => 'array',
            'facilities' => 'array',
            'travel' => 'array',
            'faq' => 'array',
            'latitude' => 'float',
            'longitude' => 'float',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'expected_visitors' => 'integer',
            'is_featured' => 'boolean',
            'views_count' => 'integer',
            'published_at' => 'datetime',
        ];
    }

    public function halls(): HasMany
    {
        return $this->hasMany(ExpoHall::class)->orderBy('position');
    }

    public function booths(): HasMany
    {
        return $this->hasMany(ExpoBooth::class);
    }

    public function exhibitors(): HasMany
    {
        return $this->hasMany(ExpoExhibitor::class);
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(ExpoSession::class);
    }

    public function announcements(): HasMany
    {
        return $this->hasMany(ExpoAnnouncement::class);
    }

    public function visits(): HasMany
    {
        return $this->hasMany(ExpoVisit::class);
    }

    public function staff(): HasMany
    {
        return $this->hasMany(ExpoStaff::class);
    }

    public function ticketEvent(): BelongsTo
    {
        return $this->belongsTo(BookingEvent::class, 'ticket_event_id');
    }

    public function organizer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'organizer_user_id');
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->whereIn('status', [self::STATUS_PUBLISHED, self::STATUS_ENDED]);
    }

    /**
     * The fair a visitor may look at today. Dates are compared as calendar days because
     * the stored start and end are wall-clock times at the venue while this application
     * runs on UTC; comparing them as instants would hide a fair for hours either side of
     * its own opening day.
     */
    public function scopeOpen(Builder $query): Builder
    {
        $today = Carbon::now(self::FALLBACK_TIMEZONE)->toDateString();

        return $query->published()->whereDate('starts_at', '<=', $today)->whereDate('ends_at', '>=', $today);
    }

    /**
     * Every timing question is answered on the venue's clock, not the server's, so the
     * open chip, the day counter and the programme agree with the notice board at the gate.
     */
    public function venueTimezone(): string
    {
        return (string) ($this->timezone ?: config('atutu.expo.timezone', self::FALLBACK_TIMEZONE));
    }

    public function localNow(): Carbon
    {
        return Carbon::now($this->venueTimezone());
    }

    /**
     * Re-reads a stored wall-clock stamp in the venue's zone. Left alone, a datetime
     * written as "09:00" at Naypyidaw is read as 09:00 UTC and every door time lands in
     * the local afternoon.
     */
    public function wall(mixed $value): ?Carbon
    {
        if ($value === null) {
            return null;
        }

        $stamp = $value instanceof Carbon ? $value : Carbon::parse((string) $value);

        return Carbon::parse($stamp->format('Y-m-d H:i:s'), $this->venueTimezone());
    }

    public function isOpenNow(): bool
    {
        return $this->doorsState()['state'] === 'open';
    }

    /**
     * Open days span weeks but the doors are only shut between them, so the wall-clock
     * window decides "closed for today" rather than the fair's overall end date.
     */
    public function withinDoorsHours(): bool
    {
        if (! $this->daily_open_time || ! $this->daily_close_time) {
            return $this->isOpenDates();
        }

        $now = $this->localNow();
        $day = $now->toDateString();
        $open = Carbon::parse($day.' '.$this->daily_open_time.':00', $this->venueTimezone());
        $close = Carbon::parse($day.' '.$this->daily_close_time.':00', $this->venueTimezone());

        return $now->betweenIncluded($open, $close) && $this->isOpenDates();
    }

    /** The fair runs across these dates, ignoring whether the doors are open this minute. */
    public function isOpenDates(): bool
    {
        $start = $this->wall($this->starts_at);
        $end = $this->wall($this->ends_at);

        return $start !== null && $end !== null
            && $this->localNow()->betweenIncluded($start->copy()->startOfDay(), $end->copy()->endOfDay());
    }

    public function dayNumber(): int
    {
        $start = $this->wall($this->starts_at);

        if ($start === null) {
            return 0;
        }

        return max(1, $start->copy()->startOfDay()->diffInDays($this->localNow()->startOfDay()) + 1);
    }

    public function dayCount(): int
    {
        $start = $this->wall($this->starts_at);
        $end = $this->wall($this->ends_at);

        if ($start === null || $end === null) {
            return 0;
        }

        return max(1, $start->copy()->startOfDay()->diffInDays($end->copy()->startOfDay()) + 1);
    }

    /**
     * Where in the day the fair sits, decided once so the two label languages cannot grow
     * apart and disagree about whether the doors are open.
     *
     * @return array{state: string, day: int, total: int}
     */
    public function doorsState(): array
    {
        if ($this->status === self::STATUS_DRAFT) {
            return ['state' => 'draft', 'day' => 0, 'total' => 0];
        }

        if ($this->status === self::STATUS_CANCELLED) {
            return ['state' => 'cancelled', 'day' => 0, 'total' => 0];
        }

        $now = $this->localNow();
        $start = $this->wall($this->starts_at);
        $end = $this->wall($this->ends_at);

        if ($start === null || $end === null) {
            return ['state' => 'draft', 'day' => 0, 'total' => 0];
        }

        if ($now->lessThan($start->copy()->startOfDay())) {
            return ['state' => 'upcoming', 'day' => 0, 'total' => $this->dayCount()];
        }

        if ($now->greaterThan($end->copy()->endOfDay())) {
            return ['state' => 'ended', 'day' => $this->dayCount(), 'total' => $this->dayCount()];
        }

        if ($this->withinDoorsHours()) {
            return ['state' => 'open', 'day' => $this->dayNumber(), 'total' => $this->dayCount()];
        }

        $close = Carbon::parse($now->toDateString().' '.$this->daily_close_time.':00', $this->venueTimezone());

        return $now->lessThan($close)
            ? ['state' => 'before_doors', 'day' => $this->dayNumber(), 'total' => $this->dayCount()]
            : ['state' => 'after_doors', 'day' => $this->dayNumber(), 'total' => $this->dayCount()];
    }

    /** The one sentence a visitor reads at the top of the page, on the venue's clock. */
    public function doorsLabel(): string
    {
        $state = $this->doorsState();

        return match ($state['state']) {
            'draft' => 'Not announced yet',
            'cancelled' => 'Cancelled',
            'upcoming' => 'Opens '.$this->starts_at?->format('M j'),
            'ended' => 'Concluded',
            'open' => 'Open now · Day '.$state['day'].' of '.$state['total'],
            'before_doors' => 'Closed until '.$this->daily_open_time,
            default => 'Closed for today · Day '.$state['day'].' of '.$state['total'],
        };
    }

    /**
     * The same sentence in Burmese, worded from the same state so the two can never claim
     * different things about the doors.
     */
    public function doorsLabelMy(): string
    {
        $state = $this->doorsState();

        return match ($state['state']) {
            'draft' => 'မကြေညာရသေး',
            'cancelled' => 'ပျက်သိမ်းထားသည်',
            'upcoming' => 'မဖွင့်ရသေး',
            'ended' => 'ပြီးဆုံးပြီ',
            'open' => 'ဖွင့်ထားသည် · ရက် '.$state['day'].' / '.$state['total'],
            'before_doors' => 'တံခါးပိတ် · '.$this->daily_open_time.' နာရီတွင် ဖွင့်မည်',
            default => 'ယနေ့အတွက် ပိတ်ပြီ · ရက် '.$state['day'].' / '.$state['total'],
        };
    }
}
