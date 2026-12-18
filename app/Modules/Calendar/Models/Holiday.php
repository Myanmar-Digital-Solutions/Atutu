<?php

namespace App\Modules\Calendar\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A day the country, a community or a workplace stops — or a day it declares open when
 * the almanac would have it closed.
 *
 * This is data and stays data. No formula says 4 January is Armed Forces Day, and the
 * dates that do follow from a lunar rule (a full moon of Kason, the ten waning days after
 * Thadingyut) are derived by `BurmeseCalendar::observances()` and written here as rows so
 * an operator can move one when the Advisory Board proclaims a different day without a
 * code change. `rule` records why a row sits where it does, which is the difference
 * between a list a person can maintain and a list nobody dares edit.
 */
class Holiday extends Model
{
    public const KIND_PUBLIC = 'public';

    public const KIND_RELIGIOUS = 'religious';

    public const KIND_NATIONAL = 'national';

    public const KIND_OBSERVANCE = 'observance';

    public const KIND_WORKDAY = 'workday';

    public const KINDS = [
        self::KIND_PUBLIC,
        self::KIND_RELIGIOUS,
        self::KIND_NATIONAL,
        self::KIND_OBSERVANCE,
        self::KIND_WORKDAY,
    ];

    protected $table = 'calendar_holidays';

    protected $fillable = [
        'date',
        'year',
        'name',
        'name_myanmar',
        'description',
        'kind',
        'closed',
        'rule',
        'weekday_shift',
        'regions',
        'source',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'year' => 'integer',
            'closed' => 'boolean',
            'weekday_shift' => 'integer',
            'regions' => 'array',
        ];
    }

    protected static function booted(): void
    {
        // The year column is a derived index, not an independent fact: a row whose year
        // disagreed with its date would drop out of a year query while showing in a
        // range query, which is the kind of bug nobody can see in an admin table.
        static::saving(function (self $holiday): void {
            $holiday->year ??= (int) $holiday->date?->format('Y');

            if ($holiday->date && $holiday->year !== (int) $holiday->date->format('Y')) {
                $holiday->year = (int) $holiday->date->format('Y');
            }
        });
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @param  Builder<self>  $query */
    public function scopeClosed(Builder $query): void
    {
        $query->where('closed', true)->where('kind', '!=', self::KIND_OBSERVANCE);
    }

    /** @param  Builder<self>  $query */
    public function scopeBetween(Builder $query, string $from, string $to): void
    {
        $query->whereBetween('date', [$from, $to]);
    }

    /** @param  Builder<self>  $query */
    public function scopeYear(Builder $query, int $year): void
    {
        $query->where('year', $year)->orderBy('date');
    }

    /** The row as the almanac-facing payload the API and the desk both read. */
    public function toAlmanac(): array
    {
        return [
            'key' => 'holiday:'.$this->id,
            'date' => $this->date->format('Y-m-d'),
            'title' => $this->name,
            'title_my' => $this->name_myanmar,
            'kind' => $this->kind,
            'closed' => $this->closed,
            'rule' => $this->rule,
            'source' => $this->source,
        ];
    }
}
