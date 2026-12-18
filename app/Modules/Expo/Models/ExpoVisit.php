<?php

namespace App\Modules\Expo\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class ExpoVisit extends Model
{
    public const UPDATED_AT = null;

    public const TARGET_PAGE = 'page';

    public const TARGET_HALL = 'hall';

    public const TARGET_BOOTH = 'booth';

    public const TARGET_EXHIBITOR = 'exhibitor';

    public const TARGET_SESSION = 'session';

    public const TARGET_SEARCH = 'search';

    public const ENTRY_WEB = 'web';

    public const ENTRY_APP = 'app';

    public const ENTRY_QR = 'qr';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'expo_event_id',
        'target_kind',
        'target_id',
        'expo_hall_id',
        'expo_booth_id',
        'expo_exhibitor_id',
        'entry',
        'source',
        'visitor_token',
        'user_id',
        'visit_date',
        'visit_hour',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'target_id' => 'integer',
            'visit_date' => 'date',
            'visit_hour' => 'integer',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(ExpoEvent::class, 'expo_event_id');
    }

    public function booth(): BelongsTo
    {
        return $this->belongsTo(ExpoBooth::class, 'expo_booth_id');
    }

    public function exhibitor(): BelongsTo
    {
        return $this->belongsTo(ExpoExhibitor::class, 'expo_exhibitor_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * One venue day of traffic. `whereDate` rather than equality: the column carries a date
     * cast, so the stored text can hold a zero time, and `= 'Y-m-d'` matches nothing on a
     * database with no date affinity — MySQL coerces the row, SQLite returns a quiet zero.
     */
    public function scopeOnDate(Builder $query, string $date): Builder
    {
        return $query->whereDate('visit_date', $date);
    }

    /**
     * The anonymous id a visitor's browser carries. It is a random token we hand out,
     * not a fingerprint of anything real, so one device's day of browsing can be
     * counted as one visitor without the platform ever storing who they were.
     */
    public static function issueVisitorToken(): string
    {
        return Str::lower(Str::random(40));
    }

    /**
     * The day and hour buckets are the venue's own, because a hall manager reading a 14:00
     * crowd peak means half past two at the gate, not half past seven on the server clock.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function record(
        int $eventId,
        array $attributes,
        ?Carbon $at = null,
        string $zone = ExpoEvent::FALLBACK_TIMEZONE,
    ): self {
        $moment = $at ?? Carbon::now();
        $local = $moment->copy()->timezone($zone);

        return self::query()->create($attributes + [
            'expo_event_id' => $eventId,
            'target_kind' => self::TARGET_PAGE,
            'entry' => self::ENTRY_WEB,
            'visit_date' => $local->toDateString(),
            'visit_hour' => (int) $local->format('G'),
            'created_at' => $moment,
        ]);
    }
}
