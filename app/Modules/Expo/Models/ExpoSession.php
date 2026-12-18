<?php

namespace App\Modules\Expo\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

class ExpoSession extends Model
{
    public const KIND_SEMINAR = 'seminar';

    public const KIND_PRESENTATION = 'presentation';

    public const KIND_NETWORKING = 'networking';

    public const KIND_DEMO = 'demo';

    public const KIND_CEREMONY = 'ceremony';

    public const KIND_B2B = 'b2b';

    public const KIND_WORKSHOP = 'workshop';

    /**
     * @var list<string>
     */
    public const KINDS = [
        self::KIND_SEMINAR,
        self::KIND_PRESENTATION,
        self::KIND_NETWORKING,
        self::KIND_DEMO,
        self::KIND_CEREMONY,
        self::KIND_B2B,
        self::KIND_WORKSHOP,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'expo_event_id',
        'expo_hall_id',
        'title',
        'title_myanmar',
        'description',
        'kind',
        'starts_at',
        'ends_at',
        'speaker',
        'speaker_org',
        'language',
        'interpretation',
        'room',
        'capacity',
        'registration_required',
        'status',
        'position',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'interpretation' => 'array',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'capacity' => 'integer',
            'registration_required' => 'boolean',
            'position' => 'integer',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(ExpoEvent::class, 'expo_event_id');
    }

    public function hall(): BelongsTo
    {
        return $this->belongsTo(ExpoHall::class, 'expo_hall_id');
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', 'published');
    }

    /**
     * Ends_at holds a wall-clock time at the venue and the application runs on UTC, so
     * "upcoming" is decided against the venue's own clock rather than the server's.
     */
    public function scopeUpcoming(Builder $query): Builder
    {
        return $query->where('ends_at', '>=', Carbon::now(ExpoEvent::FALLBACK_TIMEZONE)->format('Y-m-d H:i:s'));
    }

    public function isLive(): bool
    {
        $zone = ExpoEvent::FALLBACK_TIMEZONE;
        $now = Carbon::now($zone);

        $start = $this->starts_at === null ? null : Carbon::parse($this->starts_at->format('Y-m-d H:i:s'), $zone);
        $end = $this->ends_at === null ? null : Carbon::parse($this->ends_at->format('Y-m-d H:i:s'), $zone);

        return $start !== null && $end !== null && $now->betweenIncluded($start, $end);
    }
}
