<?php

declare(strict_types=1);

namespace App\Modules\Harvest\Models;

use App\Modules\Harvest\Support\HarvestTargets;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * One place the platform reads content from.
 *
 * A source is a description of a fetch, not the fetch itself: which connector
 * shape it is, which hosts it may be talked to, and what to do when something it
 * already supplied moves. Keeping that in a row an operator edits — rather than in
 * `.env` — is what makes a new feed a five-minute job instead of a deploy.
 */
class HarvestSource extends Model
{
    public const KIND_OVERPASS = 'overpass';

    public const KIND_WIKTIONARY = 'wiktionary';

    public const KIND_COMMONS = 'commons';

    public const KIND_JSON = 'json';

    public const KIND_HTML = 'html';

    public const KIND_FILE = 'file';

    public const KINDS = [
        self::KIND_OVERPASS,
        self::KIND_WIKTIONARY,
        self::KIND_COMMONS,
        self::KIND_JSON,
        self::KIND_HTML,
        self::KIND_FILE,
    ];

    /** A changed row is proposed to an admin before it touches the catalogue. */
    public const ON_CHANGE_APPROVE = 'approve';

    /** A trusted feed may move a catalogue row by itself. */
    public const ON_CHANGE_AUTO = 'auto';

    /** Freeze what is already published and keep only genuinely new rows. */
    public const ON_CHANGE_IGNORE = 'ignore';

    public const ON_CHANGES = [
        self::ON_CHANGE_APPROVE,
        self::ON_CHANGE_AUTO,
        self::ON_CHANGE_IGNORE,
    ];

    public const SCHEDULE_HOURLY = 'hourly';

    public const SCHEDULE_DAILY = 'daily';

    public const SCHEDULE_WEEKLY = 'weekly';

    public const SCHEDULES = [
        self::SCHEDULE_HOURLY,
        self::SCHEDULE_DAILY,
        self::SCHEDULE_WEEKLY,
    ];

    public const RUN_OK = 'ok';

    public const RUN_PARTIAL = 'partial';

    public const RUN_FAILED = 'failed';

    protected $fillable = [
        'slug',
        'name',
        'target',
        'kind',
        'url',
        'query',
        'hosts',
        'params',
        'on_change',
        'review_required',
        'max_items',
        'schedule',
        'enabled',
        'last_run_at',
        'last_status',
        'last_error',
        'last_counts',
        'notes',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'hosts' => 'array',
            'params' => 'array',
            'last_counts' => 'array',
            'last_run_at' => 'datetime',
            'review_required' => 'boolean',
            'enabled' => 'boolean',
            'max_items' => 'integer',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(HarvestItem::class);
    }

    public function scopeEnabled(Builder $query): Builder
    {
        return $query->where('enabled', true);
    }

    public function scopeForTarget(Builder $query, string $target): Builder
    {
        return $query->where('target', $target);
    }

    /**
     * Hosts this source may be fetched from: its own list, then the platform list.
     *
     * @return list<string>
     */
    public function allowedHosts(): array
    {
        $configured = array_map(
            static fn (string $host): string => strtolower(trim($host)),
            (array) $this->hosts,
        );

        $global = array_map(
            static fn (string $host): string => strtolower(trim($host)),
            (array) config('harvest.hosts', []),
        );

        return array_values(array_unique(array_filter(array_merge($configured, $global))));
    }

    public function targetLabel(): string
    {
        return HarvestTargets::label((string) $this->target);
    }

    public function kindLabel(): string
    {
        return (string) match ((string) $this->kind) {
            self::KIND_OVERPASS => 'OpenStreetMap (Overpass)',
            self::KIND_WIKTIONARY => 'Wiktionary',
            self::KIND_COMMONS => 'Wikimedia Commons',
            self::KIND_JSON => 'JSON feed',
            self::KIND_HTML => 'Web page',
            self::KIND_FILE => 'Local file',
            default => ucfirst((string) $this->kind),
        };
    }

    public function onChangeLabel(): string
    {
        return (string) match ((string) $this->on_change) {
            self::ON_CHANGE_AUTO => 'Apply changes without review',
            self::ON_CHANGE_IGNORE => 'Keep what is published',
            default => 'Ask before changing',
        };
    }

    public function rowsPerRun(): int
    {
        return max(1, min(
            (int) ($this->max_items ?: 100),
            (int) config('harvest.max_items_per_run', 120),
        ));
    }

    /**
     * Whether the scheduler should run this source now.
     *
     * The cadence is the source's own, so an Overpass pull that takes a minute can
     * be hourly while a Commons search waits a week — the point is that a feed is
     * polled no more often than it actually changes. Anything that has never run is
     * due, which is what makes a freshly created source useful without waiting for
     * midnight.
     */
    public function isDue(?\DateTimeInterface $now = null): bool
    {
        if (! $this->enabled || ! HarvestTargets::isEnabled((string) $this->target)) {
            return false;
        }

        $now = $now instanceof \DateTimeInterface ? Carbon::instance($now) : Carbon::now();

        if ($this->last_run_at === null) {
            return true;
        }

        $since = match ((string) $this->schedule) {
            self::SCHEDULE_HOURLY => $now->copy()->subHour(),
            self::SCHEDULE_WEEKLY => $now->copy()->subWeek(),
            default => $now->copy()->subDay(),
        };

        return $this->last_run_at->lte($since);
    }

    /**
     * @param  array<string, int>  $counts
     */
    public function recordRun(string $status, array $counts, ?string $error = null): void
    {
        $this->forceFill([
            'last_run_at' => now(),
            'last_status' => $status,
            'last_counts' => $counts,
            'last_error' => $error === null ? null : Str::limit($error, 500),
        ])->save();
    }

    public static function slugFor(string $name, string $target): string
    {
        $base = Str::slug($name) !== '' ? Str::slug($name) : Str::slug($target).'-source';

        $slug = $base;
        $suffix = 2;

        while (static::query()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.(string) $suffix;
            $suffix++;
        }

        return $slug;
    }
}
