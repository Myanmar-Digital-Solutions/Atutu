<?php

namespace App\Modules\Calendar\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A proclaimed correction to what the arithmetic says for one day.
 *
 * The Burmese calendar's civil boundaries are set each year by the Myanmar Calendar
 * Advisory Board, which adjusts its intercalation schedule rather than publishing a
 * formula, so a computation can disagree with the printed almanac at a boundary. Rather
 * than bend the astronomy to chase one year's announcement, the day keeps its computed
 * value and this row carries the proclamation on top of it: every field is optional, so
 * a row can correct a single lunar day, rename a month, or move a whole year's New Year.
 *
 * One row per date. `BurmeseCalendar::forDate()` supplies everything a row does not.
 */
class DayOverride extends Model
{
    public const SOURCE_BOARD = 'advisory_board';

    public const SOURCE_ALMANAC = 'printed_almanac';

    public const SOURCE_PLATFORM = 'platform';

    protected $table = 'calendar_overrides';

    protected $fillable = [
        'date',
        'year',
        'month_key',
        'intercalary',
        'half',
        'lunar_day',
        'new_year_date',
        'note',
        'source',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'year' => 'integer',
            'intercalary' => 'boolean',
            'lunar_day' => 'integer',
            'new_year_date' => 'date',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $override): void {
            $override->year ??= (int) $override->date?->format('Y');
        });
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** The parts this row actually decides; the rest is still computed. */
    public function covers(): array
    {
        return array_values(array_filter([
            $this->month_key ? 'month' : null,
            $this->lunar_day ? 'lunar day' : null,
            $this->new_year_date ? 'new year' : null,
        ]));
    }
}
