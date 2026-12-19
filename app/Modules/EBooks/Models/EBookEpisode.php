<?php

namespace App\Modules\EBooks\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One part of a sequence: chapter 41 of a serial, the March issue of a magazine, page-set
 * 12 of a cartoon. `body` is what the in-app reader lays out when a run ships text rather
 * than a file, and `file_path` is what it opens when an issue ships as a PDF.
 *
 * `status` and `published_at` are separate because a daily novel is written the night
 * before: an editor schedules 06:00 and the next chapter appears without anyone pressing
 * a button at dawn.
 */
class EBookEpisode extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_SCHEDULED = 'scheduled';

    public const STATUS_PUBLISHED = 'published';

    public const STATUSES = [self::STATUS_DRAFT, self::STATUS_SCHEDULED, self::STATUS_PUBLISHED];

    public const FORMAT_TEXT = 'text';

    public const FORMAT_HTML = 'html';

    protected $table = 'ebook_episodes';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'series_id',
        'number',
        'title',
        'title_my',
        'format',
        'body',
        'file_path',
        'file_mime',
        'file_size_kb',
        'pages',
        'cover_path',
        'issue_label',
        'status',
        'published_at',
        'word_count',
        'view_count',
        'is_free',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'file_size_kb' => 'integer',
            'pages' => 'integer',
            'published_at' => 'datetime',
            'word_count' => 'integer',
            'view_count' => 'integer',
            'is_free' => 'boolean',
        ];
    }

    public function series(): BelongsTo
    {
        return $this->belongsTo(EBookSeries::class, 'series_id');
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PUBLISHED)->where('published_at', '<=', now());
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeUnpublishedPast(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_SCHEDULED)->whereNotNull('published_at')->where('published_at', '<=', now());
    }

    public function isPublished(): bool
    {
        return $this->status === self::STATUS_PUBLISHED && $this->published_at !== null && $this->published_at->isPast();
    }

    public function hasBody(): bool
    {
        return trim((string) $this->body) !== '';
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(bool $withBody = false): array
    {
        $row = [
            'id' => (int) $this->id,
            'series_id' => (int) $this->series_id,
            'number' => (int) $this->number,
            'title' => $this->title,
            'title_my' => $this->title_my,
            'issue_label' => $this->issue_label,
            'format' => $this->format,
            'cover_url' => $this->fileCover(),
            'pages' => $this->pages === null ? null : (int) $this->pages,
            'word_count' => (int) $this->word_count,
            'view_count' => (int) $this->view_count,
            'free' => (bool) $this->is_free,
            'has_file' => $this->file_path !== null && $this->file_path !== '',
            'published_at' => optional($this->published_at)->toIso8601String(),
        ];

        if ($withBody) {
            $row['body'] = $this->body;
        }

        return $row;
    }

    /**
     * A magazine issue draws its own cover when it has one; otherwise the run's cover
     * stands in, which is what the shelf rail needs.
     */
    private function fileCover(): ?string
    {
        return $this->cover_path !== null && $this->cover_path !== '' ? $this->cover_path : null;
    }
}
