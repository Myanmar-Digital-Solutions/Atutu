<?php

namespace App\Modules\EBooks\Models;

use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\Publisher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A sequence of parts sold as one title: the daily novel, the monthly magazine, the
 * cartoon run. They share a shape — a numbered sequence with an expected rhythm — so
 * they share a table and differ by `kind` and `cadence`, which is also what the client
 * draws differently.
 */
class EBookSeries extends Model
{
    public const KIND_SERIES = 'series';

    public const KIND_MAGAZINE = 'magazine';

    public const KIND_COMIC = 'comic';

    public const KINDS = [self::KIND_SERIES, self::KIND_MAGAZINE, self::KIND_COMIC];

    public const CADENCE_DAILY = 'daily';

    public const CADENCE_WEEKLY = 'weekly';

    public const CADENCE_MONTHLY = 'monthly';

    public const CADENCE_IRREGULAR = 'irregular';

    public const CADENCES = [self::CADENCE_DAILY, self::CADENCE_WEEKLY, self::CADENCE_MONTHLY, self::CADENCE_IRREGULAR];

    protected $table = 'ebook_series';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'product_id',
        'slug',
        'kind',
        'cadence',
        'summary',
        'summary_my',
        'cover_path',
        'publisher_id',
        'free_episodes',
        'position',
        'is_active',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'free_episodes' => 'integer',
            'position' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function publisher(): BelongsTo
    {
        return $this->belongsTo(Publisher::class);
    }

    public function episodes(): HasMany
    {
        return $this->hasMany(EBookEpisode::class, 'series_id');
    }

    public function publishedEpisodes(): HasMany
    {
        return $this->episodes()
            ->where('status', EBookEpisode::STATUS_PUBLISHED)
            ->where('published_at', '<=', now())
            ->orderByDesc('number');
    }

    public function follows(): HasMany
    {
        return $this->hasMany(EBookSeriesFollow::class, 'series_id');
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true)->orderBy('position')->orderByDesc('id');
    }

    public function latestEpisode(): ?EBookEpisode
    {
        return $this->publishedEpisodes()->first();
    }

    /**
     * An episode is free to a non-subscriber when the publisher says so, and for the
     * first `free_episodes` of a run — the sample that makes a reader start a serial.
     */
    public function opensFree(EBookEpisode $episode): bool
    {
        return $episode->is_free || (int) $episode->number <= max(0, (int) $this->free_episodes);
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return [
            'id' => (int) $this->id,
            'product_id' => (int) $this->product_id,
            'slug' => $this->slug,
            'kind' => $this->kind,
            'cadence' => $this->cadence,
            'summary' => $this->summary,
            'summary_my' => $this->summary_my,
            'cover_url' => $this->cover_path,
            'free_episodes' => (int) $this->free_episodes,
            'position' => (int) $this->position,
        ];
    }
}
